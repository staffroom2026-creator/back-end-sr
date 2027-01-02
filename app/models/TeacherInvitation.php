<?php

class TeacherInvitation
{
    private $db;

    public function __construct()
    {
        $this->db = new Database();
    }

    public function getForTeacher($invitationId, $teacherUserId)
    {
        $this->db->query("SELECT invitations.invitation_id, invitations.school_user_id, invitations.teacher_user_id,
                                 invitations.job_id, invitations.message, invitations.status, invitations.created_at,
                                 invitations.updated_at, schools.school_name, schools.school_type, schools.country,
                                 schools.address, schools.lga, schools.state, schools.website, schools.logo_url,
                                 schools.is_verified, jobs.title AS job_title, jobs.description AS job_description,
                                 jobs.role_type, jobs.employment_type, jobs.salary_range, jobs.location AS job_location,
                                 jobs.requirements, jobs.responsibilities, jobs.teaching_level, jobs.required_experience,
                                 jobs.required_qualification
                          FROM teacher_invitations AS invitations
                          LEFT JOIN schools AS schools ON schools.school_id = invitations.school_user_id
                          LEFT JOIN jobs ON jobs.job_id = invitations.job_id
                          WHERE invitations.invitation_id = :invitation_id
                            AND invitations.teacher_user_id = :teacher_user_id");
        $this->db->bind(':invitation_id', $invitationId);
        $this->db->bind(':teacher_user_id', $teacherUserId);
        return $this->db->single();
    }

    public function updateResponse($invitationId, $teacherUserId, $status)
    {
        $this->db->query("UPDATE teacher_invitations
                          SET status = :status
                          WHERE invitation_id = :invitation_id
                            AND teacher_user_id = :teacher_user_id
                            AND status = 'sent'");
        $this->db->bind(':status', $status);
        $this->db->bind(':invitation_id', $invitationId);
        $this->db->bind(':teacher_user_id', $teacherUserId);
        return $this->db->execute() && $this->db->rowCount() > 0;
    }
}
?>
