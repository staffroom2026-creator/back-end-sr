<?php
/**
 * Interviews Controller
 * Handles school interview scheduling for applications.
 */

require_once __DIR__ . '/../helpers/MailHelper.php';

class Interviews extends Controller
{
    private $applicationModel;
    private $interviewModel;
    private $featureModel;
    private $userModel;

    public function __construct()
    {
        $this->applicationModel = $this->model('Application');
        $this->interviewModel = $this->model('Interview');
        $this->featureModel = $this->model('Feature');
        $this->userModel = $this->model('User');
    }

    public function index($applicationId = null)
    {
        if ($applicationId === null) {
            ResponseHelper::error('Application ID is required', 400);
        }

        $user = AuthMiddleware::authenticate();
        $application = $this->applicationModel->getById($applicationId);
        if (!$application) {
            ResponseHelper::error('Application not found', 404);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $hasAccess = ($user->role === 'teacher' && (string)$application->teacher_user_id === (string)$user->user_id)
                || ($user->role === 'school' && (string)$application->school_user_id === (string)$user->school_id);
            if (!$hasAccess) ResponseHelper::error('Access denied. This interview belongs to another user.', 403);
            $interviews = $this->interviewModel->getByApplication($applicationId);
            ResponseHelper::success('Interviews fetched successfully', [
                'interviews' => $interviews,
                'interview' => $interviews[0] ?? null
            ], 200, ['interviews' => $interviews]);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $user = RoleMiddleware::allow('school');
            if ((string)$application->school_user_id !== (string)$user->school_id) {
                ResponseHelper::error('Access denied. Only the job owner can manage this interview.', 403);
            }
            $data = $this->getData();
            $type = trim($data['interview_type'] ?? '');
            $date = trim($data['interview_date'] ?? '');
            $time = trim($data['interview_time'] ?? '');
            if (!in_array($type, ['virtual', 'physical'], true)) {
                ResponseHelper::error('interview_type must be virtual or physical', 400);
            }
            if ($date === '' || $time === '') {
                ResponseHelper::error('interview_date and interview_time are required', 400);
            }
            if ($type === 'virtual' && trim($data['meeting_link'] ?? '') === '') {
                ResponseHelper::error('meeting_link is required for a virtual interview', 400);
            }
            if ($type === 'physical' && trim($data['venue'] ?? '') === '') {
                ResponseHelper::error('venue is required for a physical interview', 400);
            }

            $interview = $this->interviewModel->create($applicationId, $user->school_id, [
                'interview_type' => $type,
                'interview_date' => $date,
                'interview_time' => $time,
                'venue' => trim($data['venue'] ?? '') ?: null,
                'meeting_link' => trim($data['meeting_link'] ?? '') ?: null,
                'instructions' => trim($data['instructions'] ?? '') ?: null,
                'candidate_message' => trim($data['candidate_message'] ?? '') ?: null,
                'template_name' => trim($data['template_name'] ?? '') ?: null
            ]);
            if (!$interview) {
                ResponseHelper::error('Failed to schedule interview', 500);
            }

            $this->applicationModel->updateStatus($applicationId, 'interviewing', $user->school_id, $user->user_id);
            $this->featureModel->createNotification(
                $application->teacher_user_id,
                'Interview Scheduled',
                'An interview has been scheduled for your application for ' . $application->job_title . '.',
                'interview',
                $interview->interview_id,
                'interview',
                false
            );

            $teacher = $this->userModel->findById($application->teacher_user_id);
            if ($teacher && !empty($teacher->email)) {
                MailHelper::sendTemplate(
                    $teacher->email,
                    'Interview Scheduled - StaffRoom',
                    'interview_scheduled_email',
                    [
                        'TEACHER_NAME' => $teacher->full_name ?: $teacher->email,
                        'JOB_TITLE' => $application->job_title,
                        'INTERVIEW_TYPE' => ucfirst($interview->interview_type),
                        'INTERVIEW_DATE' => $interview->interview_date,
                        'INTERVIEW_TIME' => $interview->interview_time,
                        'VENUE' => $interview->venue ?: 'Not applicable',
                        'MEETING_LINK' => $interview->meeting_link ?: 'Not applicable',
                        'INSTRUCTIONS' => $interview->instructions ?: 'No additional instructions provided.',
                        'CANDIDATE_MESSAGE' => $interview->candidate_message ?: 'No additional message provided.'
                    ]
                );
            }
            ResponseHelper::success('Interview scheduled successfully', $interview, 201, ['interview' => $interview]);
        }

        ResponseHelper::error('Method Not Allowed', 405);
    }

    public function teacherResponse($applicationId = null)
    {
        $teacher = RoleMiddleware::allow('teacher');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$applicationId) {
            ResponseHelper::error('Application ID is required', 400);
        }

        $application = $this->applicationModel->getById($applicationId);
        if (!$application || (string)$application->teacher_user_id !== (string)$teacher->user_id) {
            ResponseHelper::error('Application not found', 404);
        }

        $data = $this->getData(true);
        if (!empty($data['__invalid_json'])) ResponseHelper::error('Malformed JSON request body', 400);
        $action = trim($data['action'] ?? '');
        $response = [
            'accept' => 'accepted',
            'decline' => 'declined',
            'request_another_time' => 'reschedule_requested'
        ][$action] ?? null;
        if (!$response) ResponseHelper::error('action must be accept, decline, or request_another_time', 400);

        $proposedDate = null;
        $proposedTime = null;
        if ($response === 'reschedule_requested') {
            $proposedDate = trim($data['proposed_date'] ?? '');
            $proposedTime = trim($data['proposed_time'] ?? '');
            $date = DateTime::createFromFormat('!Y-m-d', $proposedDate);
            if (!$date || $date->format('Y-m-d') !== $proposedDate || $date < new DateTime('today')) {
                ResponseHelper::error('proposed_date must be a valid future date', 400);
            }
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $proposedTime)) {
                ResponseHelper::error('proposed_time must use HH:MM format', 400);
            }
        }

        $message = trim($data['message'] ?? '');
        if (mb_strlen($message) > 1000) ResponseHelper::error('message must not exceed 1000 characters', 400);
        $interviews = $this->interviewModel->getByApplication($applicationId);
        $scheduledInterview = null;
        foreach ($interviews as $interview) {
            if ($interview->status === 'scheduled') {
                $scheduledInterview = $interview;
                break;
            }
        }
        if (!$scheduledInterview) ResponseHelper::error('No active interview was found for this application', 404);

        $updated = $this->interviewModel->respond(
            $scheduledInterview->interview_id,
            $applicationId,
            $teacher->user_id,
            $response,
            $proposedDate ?: null,
            $proposedTime ?: null,
            $message ?: null
        );
        if (!$updated) ResponseHelper::error('The interview response could not be saved', 409);

        $responseLabel = [
            'accepted' => 'accepted the interview invitation',
            'declined' => 'declined the interview invitation',
            'reschedule_requested' => 'requested another interview time'
        ][$response];
        $this->featureModel->createSchoolNotification(
            $application->school_user_id,
            'Interview response received',
            $teacher->full_name . ' ' . $responseLabel . ($message ? ': ' . $message : ''),
            'interview_response',
            $scheduledInterview->interview_id,
            'interview',
            false
        );

        ResponseHelper::success('Interview response saved successfully', $updated, 200, ['interview' => $updated]);
    }
}
?>
