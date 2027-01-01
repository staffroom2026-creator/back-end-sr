<?php
require_once __DIR__ . '/../helpers/InterviewWorkflow.php';

/** One timeline for application and direct interviews. Notifications are not records. */
class Interview
{
    private PDO $db;
    private const SELECT = "SELECT i.*, j.job_id, j.title AS job_title, s.school_id, s.school_name, s.logo_url,
                       s.is_verified AS school_verified, CONCAT_WS(', ',s.lga,s.state) AS school_location,
                       j.description AS job_description, j.responsibilities AS job_responsibilities, j.requirements AS job_requirements,
                       t.user_id AS teacher_user_id, t.full_name AS teacher_name, a.status AS application_status,
                       'Africa/Lagos' AS timezone
                    FROM application_interviews i
                    LEFT JOIN applications a ON a.application_id=i.application_id
                    JOIN jobs j ON j.job_id=COALESCE(a.job_id,i.direct_job_id) AND j.school_id=i.school_user_id
                    JOIN schools s ON s.school_id=j.school_id
                    JOIN initkey t ON t.user_id=COALESCE(a.teacher_id,i.direct_teacher_id)";

    public function __construct(?PDO $db = null)
    {
        if (!$db) require_once dirname(__DIR__, 2) . '/config/database.php';
        $this->db = $db ?? DatabaseConnection::get();
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function atomic(callable $change)
    {
        $this->db->beginTransaction();
        try {
            $result = $change();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function scope(object $actor): array
    {
        if ($actor->role === 'teacher' && !empty($actor->user_id)) return ['teacher', $actor->user_id];
        if ($actor->role === 'school' && !empty($actor->school_id)) return ['school', $actor->school_id];
        throw new OutOfBoundsException('Recruitment access unavailable.');
    }

    public function getByApplication($applicationId)
    {
        return $this->query(self::SELECT . ' WHERE i.application_id=? ORDER BY i.created_at DESC,i.interview_id DESC',
            [$applicationId])->fetchAll(PDO::FETCH_OBJ);
    }

    public function history(object $actor, int $page, int $limit): array
    {
        [$role,$id] = $this->scope($actor);
        $page = min(1000000,max(1,$page));
        $limit = min(100,max(1,$limit));
        $offset = ($page-1)*$limit;
        $take = $limit + 1;
        $interviewScope = $role === 'teacher' ? 't.user_id' : 's.school_id';
        $inviteScope = $role === 'teacher' ? 'v.teacher_user_id' : 'v.school_user_id';
        $interviews = $this->query(self::SELECT . " WHERE $interviewScope=?
            ORDER BY i.created_at DESC, i.interview_id DESC LIMIT $take OFFSET $offset", [$id])->fetchAll(PDO::FETCH_ASSOC);
        $invitations = $this->query("SELECT v.invitation_id, v.teacher_user_id, v.school_user_id, v.school_user_id AS school_id,
            v.job_id, v.message, v.status, v.created_at, v.updated_at, s.school_name, s.logo_url, j.title AS job_title, t.full_name AS teacher_name
            FROM teacher_invitations v
            JOIN schools s ON s.school_id=v.school_user_id JOIN initkey t ON t.user_id=v.teacher_user_id
            LEFT JOIN jobs j ON j.job_id=v.job_id AND j.school_id=s.school_id
            WHERE $inviteScope=? ORDER BY v.created_at DESC, v.invitation_id DESC LIMIT $take OFFSET $offset", [$id])->fetchAll(PDO::FETCH_ASSOC);
        return [
            'interviews'=>array_slice($interviews,0,$limit),
            'invitations'=>array_slice($invitations,0,$limit),
            'page'=>$page, 'has_more'=>count($interviews)>$limit || count($invitations)>$limit
        ];
    }

    private function find(object $actor, string $id, bool $lock = false): array
    {
        [$role,$scope] = $this->scope($actor);
        $column = $role === 'teacher' ? 't.user_id' : 's.school_id';
        $row = $this->query(self::SELECT . " WHERE i.interview_id=? AND $column=?" . ($lock ? ' FOR UPDATE' : ''),
            [$id,$scope])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OutOfBoundsException('Interview not found.');
        return $row;
    }

    public function schedule(object $actor, ?string $teacherId, ?string $applicationId, array $data): array
    {
        [$role,$school] = $this->scope($actor);
        if ($role !== 'school') throw new OutOfBoundsException('School access required.');
        $schedule = InterviewWorkflow::schedule($data);
        return $this->atomic(function () use ($actor,$school,$teacherId,$applicationId,$data,$schedule) {
            if ($applicationId !== null) {
                $target = $this->query("SELECT a.teacher_id, a.job_id FROM applications a
                    JOIN jobs j ON j.job_id=a.job_id WHERE a.application_id=? AND j.school_id=?
                    AND a.status NOT IN ('withdrawn','accepted','hired','rejected','closed') FOR UPDATE",
                    [$applicationId,$school])->fetch(PDO::FETCH_ASSOC);
                if (!$target) throw new OutOfBoundsException('Active application not found.');
                $jobId = $target['job_id'];
                $teacherId = $target['teacher_id'];
            } else {
                $jobId = InterviewWorkflow::text($data,'job_id',300);
                if (!$jobId || !$teacherId) throw new InvalidArgumentException('Teacher and job are required.');
                $job = $this->query("SELECT job_id FROM jobs WHERE job_id=? AND school_id=?
                    AND status IN ('open','published','active') FOR UPDATE",[$jobId,$school])->fetchColumn();
                if (!$job) throw new OutOfBoundsException('Open school job not found.');
                $visible = $this->query("SELECT u.user_id FROM initkey u JOIN teacher_profiles p ON p.user_id=u.user_id
                    WHERE u.user_id=? AND u.role='teacher' AND u.status='active' AND u.active=1
                    AND u.deleted_at IS NULL AND p.profile_visibility='schools' FOR UPDATE",[$teacherId])->fetchColumn();
                if (!$visible) throw new OutOfBoundsException('Teacher not found.');
            }
            // Serialised on the job lock above. Retrying a lost response must not send a duplicate.
            $duplicate = $this->query(self::SELECT . " WHERE j.job_id=? AND t.user_id=? AND i.status='scheduled'
                AND i.teacher_response<>'declined' AND i.interview_date=? AND i.interview_time=? LIMIT 1 FOR UPDATE",
                [$jobId,$teacherId,$schedule['interview_date'],$schedule['interview_time']])->fetchColumn();
            if ($duplicate !== false) throw new DomainException('Interview already scheduled. Refresh to see it.');
            $id = bin2hex(random_bytes(32));
            $values = $schedule + [
                'interview_id'=>$id,'school_user_id'=>$school,'application_id'=>$applicationId,
                'direct_job_id'=>$applicationId === null ? $jobId : null,
                'direct_teacher_id'=>$applicationId === null ? $teacherId : null,
                'status'=>'scheduled','teacher_response'=>'pending'
            ];
            // Column names are internal keys from the validated schedule, never raw request keys.
            $columns = implode(',',array_keys($values));
            $params = implode(',',array_fill(0,count($values),'?'));
            $this->query("INSERT INTO application_interviews ($columns) VALUES ($params)",array_values($values));
            if ($applicationId !== null) {
                $this->query("UPDATE applications SET status='interviewing', rejection_message=NULL WHERE application_id=?",[$applicationId]);
            }
            return $this->find($actor,$id);
        });
    }

    public function respond(object $actor, string $id, array $data): array
    {
        return $this->atomic(function () use ($actor,$id,$data) {
            $row = $this->find($actor,$id,true);
            if (in_array($row['application_status'],['withdrawn','rejected','hired','accepted','closed'],true)
                && !in_array($data['action'] ?? '', ['cancel','mark_held','mark_no_show'],true)) {
                throw new DomainException('Application is no longer active.');
            }
            $changes = InterviewWorkflow::transition($row,$actor->role,$data);
            $columns = implode(',',array_map(static fn($field) => "$field=?",array_keys($changes)));
            $result = $this->query("UPDATE application_interviews SET $columns, version=version+1
                WHERE interview_id=? AND version=?", array_merge(array_values($changes),[$id,$row['version']]));
            if ($result->rowCount() !== 1) throw new DomainException('Refresh before responding.');
            return $this->find($actor,$id);
        });
    }
}
