<?php
/** Application and direct interview endpoints share the same access and transition rules. */
class Interviews extends Controller
{
    private $interviewModel;

    public function __construct()
    {
        $this->interviewModel = $this->model('Interview');
    }

    private function payload(): array
    {
        $data = $this->getData(true);
        if (!is_array($data) || !empty($data['__invalid_json'])) throw new InvalidArgumentException('Malformed request.');
        return $data;
    }

    private function run(callable $operation)
    {
        try {
            $operation();
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(),400);
        } catch (OutOfBoundsException $e) {
            ResponseHelper::error($e->getMessage(),404);
        } catch (DomainException $e) {
            ResponseHelper::error($e->getMessage(),409);
        } catch (Throwable $e) {
            error_log('Interview operation failed: ' . get_class($e));
            ResponseHelper::error('Unable to complete this interview request.',500);
        }
    }

    public function history()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') ResponseHelper::error('Method not allowed',405);
        $actor = RoleMiddleware::allow(['teacher','school']);
        header('Cache-Control: no-store, private');
        $this->run(function () use ($actor) {
            $result = $this->interviewModel->history($actor,(int)($_GET['page'] ?? 1),(int)($_GET['limit'] ?? 50));
            ResponseHelper::success('Recruitment history loaded.', $result);
        });
    }

    // Legacy application-specific GET/POST routes retain their original response shape.
    public function index($applicationId = null)
    {
        if (!$applicationId) ResponseHelper::error('Application ID is required',400);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            return $this->schedule(null,$applicationId);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') ResponseHelper::error('Method not allowed',405);
        $actor = RoleMiddleware::allow(['teacher','school']);
        $application = $this->model('Application')->getById($applicationId);
        if (!$application) ResponseHelper::error('Application not found',404);
        $allowed = $actor->role === 'teacher'
            ? (string)$application->teacher_user_id === (string)$actor->user_id
            : (string)$application->school_user_id === (string)$actor->school_id;
        if (!$allowed) ResponseHelper::error('Access denied.',403);
        header('Cache-Control: no-store, private');
        $this->run(function () use ($applicationId) {
            $all = $this->interviewModel->getByApplication($applicationId);
            ResponseHelper::success('Interviews fetched successfully',[
                'interviews'=>$all, 'interview'=>$all[0] ?? null
            ],200,['interviews'=>$all]);
        });
    }

    public function direct($userId = null)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ResponseHelper::error('Method not allowed',405);
        if (!$userId) ResponseHelper::error('Teacher ID is required',400);
        return $this->schedule($userId,null);
    }

    private function schedule($teacherId,$applicationId)
    {
        $actor = RoleMiddleware::allow('school');
        $this->run(function () use ($actor,$teacherId,$applicationId) {
            $interview = $this->interviewModel->schedule($actor,$teacherId,$applicationId,$this->payload());
            $this->notify($interview,$actor,'schedule');
            $data = $applicationId ? $interview : ['interview'=>$interview];
            ResponseHelper::success('Interview scheduled successfully',$data,201,['interview'=>$interview]);
        });
    }

    public function respond($interviewId = null)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ResponseHelper::error('Method not allowed',405);
        if (!$interviewId) ResponseHelper::error('Interview ID is required',400);
        $actor = RoleMiddleware::allow(['teacher','school']);
        $this->run(function () use ($actor,$interviewId) {
            $data = $this->payload();
            $row = $this->interviewModel->respond($actor,$interviewId,$data);
            $this->notify($row,$actor,$data['action']);
            ResponseHelper::success('Interview updated.',['interview'=>$row],200,['interview'=>$row]);
        });
    }

    // Older clients identify an application, not a specific interview. Do not let a
    // stale, unversioned response override a proposal or silently update another round.
    public function teacherResponse($applicationId = null)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ResponseHelper::error('Method not allowed',405);
        $teacher = RoleMiddleware::allow('teacher');
        if (!$applicationId) ResponseHelper::error('Application ID is required',400);
        $this->run(function () use ($teacher,$applicationId) {
            $data = $this->payload();
            $application = $this->model('Application')->getById($applicationId);
            if (!$application || (string)$application->teacher_user_id !== (string)$teacher->user_id) {
                throw new OutOfBoundsException('Application not found.');
            }
            $active = array_values(array_filter($this->interviewModel->getByApplication($applicationId),
                static fn($row) => $row->status === 'scheduled' && $row->teacher_response !== 'declined'));
            if (!$active) throw new OutOfBoundsException('No active interview for this application.');
            if (count($active) !== 1 || !in_array($data['action'] ?? '',['accept','decline','request_another_time'],true)) {
                throw new DomainException('Refresh to respond to this specific interview.');
            }
            $data['version'] ??= 1;
            $row = $this->interviewModel->respond($teacher,$active[0]->interview_id,$data);
            $this->notify($row,$teacher,$data['action']);
            ResponseHelper::success('Interview response saved successfully',$row,200,['interview'=>$row]);
        });
    }

    // Notify after commit. Transport failure cannot roll back or retry the interview.
    private function notify(array $row, object $actor, string $action): void
    {
        try {
            $feature = $this->model('Feature');
            $id = $row['interview_id'];
            $when = $row['interview_date'] . ' ' . substr($row['interview_time'],0,5) . ' WAT';
            $job = $row['job_title'];
            if ($actor->role === 'teacher') {
                $label = [
                    'accept'=>'accepted', 'decline'=>'declined', 'request_another_time'=>'requested another time for',
                    'withdraw_reschedule_request'=>'withdrew the request to reschedule',
                    'keep_current_time'=>'kept the current time for', 'accept_proposed_time'=>'accepted the proposed time for'
                ][$action];
                $feature->createSchoolNotification($row['school_id'],'Interview response received',
                    $row['teacher_name'] . " $label the $job interview. See Interviews for details.",'interview_response',$id,'interview',false);
                return;
            }
            $label = [
                'schedule'=>'scheduled', 'propose_time'=>'proposed a new time for',
                'approve_reschedule'=>'rescheduled', 'decline_reschedule'=>'declined the request to reschedule',
                'cancel'=>'cancelled', 'mark_held'=>'recorded the outcome of', 'mark_no_show'=>'recorded the outcome of'
            ][$action];
            $title = $action === 'schedule' ? 'Interview Scheduled' : 'Interview updated';
            $message = $row['school_name'] . " $label your interview for $job. Current schedule: $when. Open Interviews for details.";
            if ($action === 'cancel') $message = $row['school_name'] . " cancelled your interview for $job.";
            $feature->createNotification($row['teacher_user_id'],$title,$message,'interview',$id,'interview',false);
            $teacher = $this->model('User')->findById($row['teacher_user_id']);
            if (!$teacher || empty($teacher->email)) return;
            require_once __DIR__ . '/../helpers/MailHelper.php';
            require_once __DIR__ . '/../helpers/NotificationEmailTemplate.php';
            if ($action === 'schedule' && !$row['application_id']) {
                // Direct invitations do not imply the teacher applied or was shortlisted.
                $details = $message . "\n" . ucfirst($row['interview_type']) . ': ' .
                    ($row['meeting_link'] ?: $row['venue']) . "\n" . $row['instructions'] . "\n" . $row['candidate_message'];
                MailHelper::send($teacher->email,'Interview invitation - Staffroom',NotificationEmailTemplate::render('Interview invitation',$details));
            } elseif ($action === 'schedule') {
                MailHelper::sendTemplate($teacher->email, 'Interview Scheduled - StaffRoom','interview_scheduled_email',[
                    'TEACHER_NAME'=>$teacher->full_name ?: $teacher->email, 'JOB_TITLE'=>$job,
                    'INTERVIEW_TYPE'=>ucfirst($row['interview_type']), 'INTERVIEW_DATE'=>$row['interview_date'],
                    'INTERVIEW_TIME'=>substr($row['interview_time'],0,5) . ' WAT',
                    'VENUE'=>$row['venue'] ?: 'Not applicable', 'MEETING_LINK'=>$row['meeting_link'] ?: 'Not applicable',
                    'INSTRUCTIONS'=>$row['instructions'] ?: 'No additional instructions provided.',
                    'CANDIDATE_MESSAGE'=>$row['candidate_message'] ?: 'No additional message provided.'
                ]);
            } elseif (!in_array($action,['mark_held','mark_no_show'],true)) {
                MailHelper::send($teacher->email,'Interview updated - Staffroom',NotificationEmailTemplate::render($title,$message));
            }
        } catch (Throwable $e) {
            error_log('Interview notification unavailable: ' . get_class($e));
        }
    }
}
