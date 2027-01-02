<?php
/**
 * Notification Model
 */

class Notification
{
    private $db;

    public function __construct()
    {
        $this->db = new Database();
    }

    public function create($userId, $title, $message, $type = 'general', $relatedId = null, $relatedType = null, $schoolId = null)
    {
        $notificationId = hash('sha256', uniqid('', true) . microtime(true));
        $this->db->query("INSERT INTO notifications (notification_id, user_id, school_id, title, message, type, related_id, related_type, is_read) VALUES (:notification_id, :user_id, :school_id, :title, :message, :type, :related_id, :related_type, 0)");
        $this->db->bind(':notification_id', $notificationId);
        $this->db->bind(':school_id', $schoolId);
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':title', $title);
        $this->db->bind(':message', $message);
        $this->db->bind(':type', $type);
        $this->db->bind(':related_id', $relatedId);
        $this->db->bind(':related_type', $relatedType);
        return $this->db->execute();
    }

    public function getByUser($userId, $page = 1, $perPage = 10, $schoolId = null)
    {
        $scope = $schoolId !== null ? 'notifications.school_id = :user_id' : 'notifications.user_id = :user_id AND notifications.school_id IS NULL';
        $userId = $schoolId ?? $userId;
        $page = max(1, (int)$page);
        $perPage = min(50, max(1, (int)$perPage));
        $offset = ($page - 1) * $perPage;
        $this->db->query("SELECT COUNT(*) AS total FROM notifications WHERE {$scope}");
        $this->db->bind(':user_id', $userId);
        $total = (int)$this->db->single()->total;
        $this->db->query("SELECT notifications.*,
                                 invitations.invitation_id,
                                 invitations.status AS invitation_status,
                                 invitations.job_id,
                                 invitations.school_user_id,
                                 schools.school_name,
                                 schools.school_type,
                                 schools.address AS school_address,
                                 schools.lga AS school_lga,
                                 schools.state AS school_state,
                                 schools.website AS school_website,
                                 schools.logo_url AS school_logo_url,
                                 jobs.title AS job_title,
                                 jobs.description AS job_description,
                                 jobs.role_type,
                                 jobs.employment_type,
                                 jobs.salary_range,
                                 jobs.location AS job_location,
                                 jobs.teaching_level,
                                 jobs.requirements,
                                 jobs.responsibilities
                          FROM notifications
                          LEFT JOIN teacher_invitations AS invitations
                            ON notifications.related_type = 'invitation'
                           AND invitations.invitation_id = notifications.related_id
                           AND invitations.teacher_user_id = notifications.user_id
                          LEFT JOIN schools AS schools ON schools.school_id = invitations.school_user_id
                          LEFT JOIN jobs ON jobs.job_id = invitations.job_id
                          WHERE {$scope}
                          ORDER BY notifications.created_at DESC
                          LIMIT :limit OFFSET :offset");
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':limit', $perPage, PDO::PARAM_INT);
        $this->db->bind(':offset', $offset, PDO::PARAM_INT);
        return ['data' => $this->db->resultSet(), 'pagination' => $this->pagination($page, $perPage, $total), 'unread_count' => $this->unreadCount($userId, $schoolId)];
    }

    public function markAsRead($id, $userId, $schoolId = null)
    {
        $scope = $schoolId !== null ? 'notifications.school_id = :user_id' : 'notifications.user_id = :user_id AND notifications.school_id IS NULL';
        $userId = $schoolId ?? $userId;
        $this->db->query("SELECT notification_id FROM notifications WHERE notification_id = :id AND {$scope}");
        $this->db->bind(':id', $id);
        $this->db->bind(':user_id', $userId);
        if (!$this->db->single()) {
            return false;
        }

        $this->db->query("UPDATE notifications SET is_read = 1 WHERE notification_id = :id AND {$scope}");
        $this->db->bind(':id', $id);
        $this->db->bind(':user_id', $userId);
        $this->db->execute();
        return true;
    }

    public function unreadCount($userId, $schoolId = null)
    {
        $scope = $schoolId !== null ? 'notifications.school_id = :user_id' : 'notifications.user_id = :user_id AND notifications.school_id IS NULL';
        $userId = $schoolId ?? $userId;
        $this->db->query("SELECT COUNT(*) AS total FROM notifications WHERE {$scope} AND is_read = 0");
        $this->db->bind(':user_id', $userId);
        return (int)$this->db->single()->total;
    }

    public function delete($id, $userId, $schoolId = null)
    {
        $scope = $schoolId !== null ? 'notifications.school_id = :user_id' : 'notifications.user_id = :user_id AND notifications.school_id IS NULL';
        $userId = $schoolId ?? $userId;
        $this->db->query("DELETE FROM notifications WHERE notification_id = :id AND {$scope}");
        $this->db->bind(':id', $id);
        $this->db->bind(':user_id', $userId);
        return $this->db->execute() && $this->db->rowCount() > 0;
    }

    private function pagination($page, $perPage, $total)
    {
        $lastPage = $total > 0 ? (int)ceil($total / $perPage) : 1;
        return ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage, 'has_more' => $page < $lastPage];
    }
}
?>
