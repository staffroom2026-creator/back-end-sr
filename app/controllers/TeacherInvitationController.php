<?php

class TeacherInvitationController extends Controller
{
    private $invitationModel;
    private $featureModel;

    public function __construct()
    {
        $this->invitationModel = $this->model('TeacherInvitation');
        $this->featureModel = $this->model('Feature');
    }

    public function show($invitationId = null)
    {
        $teacher = RoleMiddleware::allow('teacher');
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !$invitationId) {
            ResponseHelper::error('Invitation ID is required', 400);
        }

        $invitation = $this->invitationModel->getForTeacher($invitationId, $teacher->user_id);
        if (!$invitation) ResponseHelper::error('Invitation not found', 404);
        ResponseHelper::success('Teacher invitation fetched successfully', $this->formatInvitation($invitation), 200, [
            'invitation' => $this->formatInvitation($invitation)
        ]);
    }

    public function respond($invitationId = null)
    {
        $teacher = RoleMiddleware::allow('teacher');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$invitationId) {
            ResponseHelper::error('Invitation ID is required', 400);
        }

        $data = $this->getData(true);
        if (!empty($data['__invalid_json'])) ResponseHelper::error('Malformed JSON request body', 400);
        $action = trim($data['action'] ?? '');
        $status = ['accept' => 'accepted', 'decline' => 'declined'][$action] ?? null;
        if (!$status) ResponseHelper::error('action must be accept or decline', 400);

        $invitation = $this->invitationModel->getForTeacher($invitationId, $teacher->user_id);
        if (!$invitation) ResponseHelper::error('Invitation not found', 404);
        if ($invitation->status !== 'sent') ResponseHelper::error('This invitation has already been answered', 409);
        if (!$this->invitationModel->updateResponse($invitationId, $teacher->user_id, $status)) {
            ResponseHelper::error('The invitation could not be updated', 409);
        }
        $responseText = $status === 'accepted' ? 'accepted' : 'declined';
        if (!$this->featureModel->createSchoolNotification(
            $invitation->school_user_id,
            'Teacher invitation response',
            'A teacher ' . $responseText . ' your invitation.',
            'invitation_response',
            $invitationId,
            'invitation',
            false
        )) {
            error_log('Failed to notify school about a teacher invitation response.');
        }

        ResponseHelper::success('Invitation response saved successfully', [
            'invitation_id' => $invitationId,
            'status' => $status
        ], 200, ['invitation_id' => $invitationId, 'status' => $status]);
    }

    private function formatInvitation($invitation)
    {
        $data = (array)$invitation;
        $school = [
            'id' => $data['school_user_id'],
            'name' => $data['school_name'] ?? '',
            'school_type' => $data['school_type'] ?? '',
            'country' => $data['country'] ?? '',
            'address' => $data['address'] ?? '',
            'lga' => $data['lga'] ?? '',
            'state' => $data['state'] ?? '',
            'location' => implode(', ', array_filter([$data['lga'] ?? '', $data['state'] ?? '', $data['country'] ?? ''])),
            'website' => $data['website'] ?? '',
            'logo_url' => $data['logo_url'] ?? '',
            'is_verified' => $data['is_verified'] ?? false
        ];
        $job = null;
        if (!empty($data['job_id']) && !empty($data['job_title'])) {
            $job = [
                'job_id' => $data['job_id'],
                'title' => $data['job_title'],
                'description' => $data['job_description'] ?? '',
                'role_type' => $data['role_type'] ?? '',
                'employment_type' => $data['employment_type'] ?? '',
                'salary_range' => $data['salary_range'] ?? '',
                'location' => $data['job_location'] ?? '',
                'requirements' => $data['requirements'] ?? '',
                'responsibilities' => $data['responsibilities'] ?? '',
                'teaching_level' => $data['teaching_level'] ?? '',
                'required_experience' => $data['required_experience'] ?? '',
                'required_qualification' => $data['required_qualification'] ?? ''
            ];
        }

        return [
            'invitation_id' => $data['invitation_id'],
            'school_user_id' => $data['school_user_id'],
            'teacher_user_id' => $data['teacher_user_id'],
            'job_id' => $data['job_id'],
            'message' => $data['message'],
            'status' => $data['status'],
            'created_at' => $data['created_at'],
            'school' => $school,
            'job' => $job
        ];
    }
}
?>
