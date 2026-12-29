<?php
/** Institution data is no longer keyed by the person who administers it. */
require_once __DIR__ . '/SchoolMembership.php';
class SchoolProfile
{
    private $db;
    public function __construct() { $this->db = new Database(); }
    public function getByUserId($userId) {
        $schoolId=(new SchoolMembership($this->db))->activeSchoolForUser($userId);
        return $schoolId ? $this->getById($schoolId) : false;
    }
    public function getById($id) {
        $this->db->query("SELECT school_id,school_id AS user_id, profile_id,school_name,school_type,country,address,lga,state,website,email,phone,logo_url,verification_status,is_verified,setup_completed,admin_status,created_at,updated_at FROM schools WHERE school_id=:id OR profile_id=:legacy");
        $this->db->bind(':id',$id);$this->db->bind(':legacy',$id);
        return $this->db->single();
    }
    public function getSchoolIdByUserId($userId) { return (new SchoolMembership($this->db))->activeSchoolForUser($userId); }
    public function createOrUpdate($userId,$data) {
        $schoolId=$this->getSchoolIdByUserId($userId);
        if (!$schoolId) return false;
        $allowed=['school_name','school_type','country','address','lga','state','website','email','phone','logo_url','setup_completed'];
        $fields=[];$values=[];
        foreach ($allowed as $field) {
            if (array_key_exists($field,$data)) {
                $fields[]="$field=:$field";
                $values[":$field"]=$field==='setup_completed' ? (int)(bool)$data[$field] : $data[$field];
            }
        }
        if ($fields) {
            $this->db->query("UPDATE schools SET ".implode(', ',$fields)." WHERE school_id=:id");
            $this->db->bind(':id',$schoolId);
            foreach ($values as $k=>$v) $this->db->bind($k,$v);
            if (!$this->db->execute()) return false;
        }
        if (isset($data['administrator_role'])) {
            $this->db->query("UPDATE school_memberships SET administrator_position=:position WHERE school_id=:school AND user_id=:user AND status='active'");
            $this->db->bind(':position',trim($data['administrator_role']));$this->db->bind(':school',$schoolId);$this->db->bind(':user',$userId);
            return $this->db->execute();
        }
        return true;
    }
    public function updateLogo($userId,$logoUrl) { return $this->createOrUpdate($userId,['logo_url'=>$logoUrl]); }
    public function getPendingVerifications() {
        $this->db->query("SELECT s.*,s.school_id AS user_id,s.phone AS user_phone,s.admin_status AS user_status FROM schools s WHERE s.is_verified=0 OR s.verification_status='pending' ORDER BY s.profile_id");
        return $this->db->resultSet();
    }
    public function verifySchool($id,$status='verified') {
        $school=$this->getById($id);
        if (!$school) return false;
        $this->db->query("UPDATE schools SET verification_status=:status,is_verified=:verified WHERE school_id=:id");
        $this->db->bind(':status',$status);$this->db->bind(':verified',(int)($status==='verified'));$this->db->bind(':id',$school->school_id);
        if (!$this->db->execute()) return false;
        return $this->getById($school->school_id);
    }
}
