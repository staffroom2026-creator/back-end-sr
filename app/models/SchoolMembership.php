<?php
/** Resolves the institution independently of the authenticated person's identity. */
class SchoolMembership
{
    private $db;
    public function __construct($db = null) { $this->db = $db ?: new Database(); }

    public function activeSchoolForUser($userId)
    {
        $this->db->query("SELECT s.school_id FROM school_memberships m JOIN schools s ON s.school_id=m.school_id WHERE m.user_id=:id AND m.status='active' AND s.admin_status='active'");
        $this->db->bind(':id', $userId);
        $row = $this->db->single();
        return $row ? $row->school_id : null;
    }

    public function activeUserForSchool($schoolId)
    {
        $this->db->query("SELECT u.user_id,u.email,p.full_name,p.phone FROM school_memberships m JOIN initkey u ON u.user_id=m.user_id JOIN user_profiles p ON p.user_id=u.user_id WHERE m.school_id=:id AND m.status='active' AND u.active=1 AND u.status='active' AND u.deleted_at IS NULL");
        $this->db->bind(':id', $schoolId);
        return $this->db->single() ?: null;
    }

    public function current($schoolId)
    {
        $this->db->query("SELECT m.user_id,m.assigned_at,m.assigned_by,m.administrator_position,u.email,p.full_name FROM school_memberships m JOIN initkey u ON u.user_id=m.user_id JOIN user_profiles p ON p.user_id=u.user_id WHERE m.school_id=:id AND m.status='active'");
        $this->db->bind(':id', $schoolId);
        return $this->db->single() ?: null;
    }

    /** Called inside the new-school registration transaction only. */
    public function createSchool($userId, $schoolId, $profileId, $name, $type, $email, $phone)
    {
        $this->db->query("INSERT INTO schools (school_id,profile_id,school_name,school_type,email,phone) VALUES (:id,:profile,:name,:type,:email,:phone)");
        foreach ([':id'=>$schoolId,':profile'=>$profileId,':name'=>$name,':type'=>$type,':email'=>$email,':phone'=>$phone] as $k=>$v) $this->db->bind($k,$v);
        if (!$this->db->execute()) return false;
        $this->db->query("INSERT INTO school_memberships(school_id,user_id,assigned_by) VALUES (:school,:user,:actor)");
        foreach ([':school'=>$schoolId,':user'=>$userId,':actor'=>$userId] as $k=>$v) $this->db->bind($k,$v);
        return $this->db->execute();
    }

    /** Caller must authenticate an internal administrator with schools.edit. */
    public function assign($schoolId, $email, $actor)
    {
        $this->db->beginTransaction();
        try {
            $this->db->query("SELECT school_id FROM schools WHERE school_id=:id FOR UPDATE");
            $this->db->bind(':id',$schoolId);
            if (!$this->db->single()) { $this->db->rollBack(); return false; }
            $this->db->query("SELECT user_id,role FROM initkey WHERE email=:email AND active=1 AND status='active' AND deleted_at IS NULL AND email_verified_at IS NOT NULL FOR UPDATE");
            $this->db->bind(':email',$email);
            $user=$this->db->single();
            if (!$user || in_array($user->role,['admin','police'],true)) { $this->db->rollBack(); return false; }
            $this->db->query("SELECT school_id,user_id FROM school_memberships WHERE status='active' AND (school_id=:school OR user_id=:user) FOR UPDATE");
            $this->db->bind(':school',$schoolId);$this->db->bind(':user',$user->user_id);
            foreach ($this->db->resultSet() as $existing) {
                if ($existing->school_id===$schoolId && $existing->user_id===$user->user_id) { $this->db->commit(); return true; }
                $this->db->rollBack(); return false;
            }
            $this->db->query("SELECT school_id FROM school_memberships WHERE school_id=:school AND user_id=:user FOR UPDATE");
            $this->db->bind(':school',$schoolId);$this->db->bind(':user',$user->user_id);
            $previous=$this->db->single();
            $this->db->query($previous
                ? "UPDATE school_memberships SET status='active',assigned_by=:actor,assigned_at=NOW(),revoked_by=NULL,revoked_at=NULL WHERE school_id=:school AND user_id=:user"
                : "INSERT INTO school_memberships(school_id,user_id,assigned_by) VALUES (:school,:user,:actor)");
            foreach ([':school'=>$schoolId,':user'=>$user->user_id,':actor'=>$actor] as $k=>$v) $this->db->bind($k,$v);
            if (!$this->db->execute()) { $this->db->rollBack(); return false; }
            $this->db->query("UPDATE school_memberships m JOIN school_claim_requests c ON c.school_id=m.school_id AND c.user_id=m.user_id SET m.administrator_position=c.administrator_position WHERE m.school_id=:school AND m.user_id=:user AND c.status='pending' AND c.administrator_position IS NOT NULL");
            $this->db->bind(':school',$schoolId);$this->db->bind(':user',$user->user_id);$this->db->execute();
            $this->db->query("UPDATE school_onboarding_intents SET completed_at=UTC_TIMESTAMP(),completed_school_id=:school WHERE user_id=:user AND completed_at IS NULL");
            $this->db->bind(':school',$schoolId);$this->db->bind(':user',$user->user_id);$this->db->execute();
            // A verified school claim removes guest authority permanently. Migration must precede these files.
            $this->db->query("UPDATE school_guest_grants SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE school_id=:school");
            $this->db->bind(':school',$schoolId);$this->db->execute();
            $this->db->query("UPDATE school_claim_requests SET status='approved',reviewed_by=:actor,reviewed_at=UTC_TIMESTAMP() WHERE school_id=:school AND user_id=:user AND status='pending'");
            foreach([':actor'=>$actor,':school'=>$schoolId,':user'=>$user->user_id] as $k=>$v)$this->db->bind($k,$v);$this->db->execute();
            $this->db->commit(); return true;
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function revoke($schoolId, $userId, $actor)
    {
        $this->db->query("UPDATE school_memberships SET status='revoked',revoked_by=:actor,revoked_at=NOW() WHERE school_id=:school AND user_id=:user AND status='active'");
        foreach ([':school'=>$schoolId,':user'=>$userId,':actor'=>$actor] as $k=>$v) $this->db->bind($k,$v);
        return $this->db->execute() && $this->db->rowCount()===1;
    }

    public function hydrateUser($user)
    {
        if (!$user) return $user;
        $this->db->query("SELECT first_name,last_name,full_name,phone,profile_photo,notification_preferences FROM user_profiles WHERE user_id=:id");
        $this->db->bind(':id',$user->user_id);
        $profile=$this->db->single();
        if ($profile) foreach ((array)$profile as $k=>$v) $user->$k=$v;
        $user->name=$user->full_name;
        $this->db->query("SELECT role_code FROM user_roles WHERE user_id=:id");
        $this->db->bind(':id',$user->user_id);
        $roles=array_map(function($r){return $r->role_code;},$this->db->resultSet());
        $user->school_id=$this->activeSchoolForUser($user->user_id);
        if ($user->school_id) $roles[]='school';
        $user->roles=array_values(array_unique($roles));
        $user->role='user';
        foreach (['police','admin','school','teacher'] as $role) {
            if (in_array($role,$roles,true)) { $user->role=$role; break; }
        }
        $user->school_onboarding = null;
        if ($user->role === 'user' && !empty($user->email_verified_at)) {
            $this->db->query("SELECT i.user_id FROM school_onboarding_intents i WHERE i.user_id=:user AND i.completed_at IS NULL");
            $this->db->bind(':user',$user->user_id);
            if ($this->db->single()) {
                $this->db->query("SELECT c.claim_id,c.school_id,s.school_name FROM school_claim_requests c JOIN schools s ON s.school_id=c.school_id WHERE c.user_id=:user AND c.status='pending' ORDER BY c.created_at DESC LIMIT 1");
                $this->db->bind(':user',$user->user_id);
                $claim=$this->db->single();
                $user->school_onboarding=$claim ? ['state'=>'pending','claim_id'=>$claim->claim_id,'school_id'=>$claim->school_id,'school_name'=>$claim->school_name] : ['state'=>'search'];
            }
        }
        return $user;
    }
}
