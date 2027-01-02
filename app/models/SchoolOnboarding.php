<?php
/** Search-first onboarding. The signed-in person never gains access merely by matching an email. */
class SchoolOnboarding
{
    private $db;
    public function __construct($db=null) {
        if (!$db) { require_once dirname(__DIR__,2).'/config/database.php'; $db=DatabaseConnection::get(); }
        $this->db=$db;
    }
    private function q($sql,$params=[]) { $s=$this->db->prepare($sql); $s->execute($params); return $s; }
    private function one($sql,$params=[]) { return $this->q($sql,$params)->fetch(PDO::FETCH_ASSOC); }
    private function required($data,$key,$max) {
        $value=$data[$key]??null;
        if(!is_string($value)||trim($value)===''||mb_strlen(trim($value))>$max) throw new DomainException("Invalid $key",422);
        return trim($value);
    }
    private function tx($fn) {
        $this->db->beginTransaction();
        try { $out=$fn(); $this->db->commit(); return $out; }
        catch(Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); throw $e; }
    }
    private function person($id,$lock=false) {
        $row=$this->one("SELECT u.user_id,u.email,u.full_name,i.completed_at,i.completed_school_id FROM initkey u JOIN school_onboarding_intents i ON i.user_id=u.user_id WHERE u.user_id=? AND u.active=1 AND u.status='active' AND u.deleted_at IS NULL AND u.email_verified_at IS NOT NULL AND u.role IN ('user','school')".($lock?' FOR UPDATE':''),[$id]);
        if(!$row)throw new DomainException('Verified school setup account required',403);
        return $row;
    }
    private function pending($id) {
        return $this->one("SELECT claim_id,school_id FROM school_claim_requests WHERE user_id=? AND status='pending' ORDER BY created_at DESC LIMIT 1",[$id]);
    }
    private function membership($id) {
        return $this->one("SELECT school_id FROM school_memberships WHERE user_id=? AND status='active'",[$id]);
    }
    private function requireSearch($person,$id) {
        if($person['completed_at']!==null||$this->membership($id))throw new DomainException('School setup is already complete',403);
        if($this->pending($id))throw new DomainException('Your school access request is pending review',422);
    }
    public function search($id,$term) {
        $person=$this->person($id); $this->requireSearch($person,$id);
        if(!is_string($term)||mb_strlen(trim($term))>100)throw new DomainException('Invalid school search',422);
        $term=trim($term);
        if(mb_strlen($term)<2)return ['schools'=>[]];
        // Escape LIKE metacharacters: search is bounded and exposes no account or contact data.
        $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$term).'%';
        $rows=$this->q("SELECT s.school_id,s.school_name,s.school_type,s.country,s.state,s.lga,s.address,EXISTS(SELECT 1 FROM school_memberships m WHERE m.school_id=s.school_id AND m.status='active') AS claimed FROM schools s WHERE s.admin_status='active' AND (s.school_name LIKE ? ESCAPE '!' OR s.lga LIKE ? ESCAPE '!' OR s.state LIKE ? ESCAPE '!') ORDER BY s.school_name,s.school_id LIMIT 25",[$like,$like,$like])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row)$row['claimed']=(bool)$row['claimed'];
        return ['schools'=>$rows];
    }
    public function claim($id,$schoolId,$data) {
        $position=$this->required($data,'administrator_role',120);
        return $this->tx(function()use($id,$schoolId,$position){
            // Lock in the same school->person order as Staffroom membership assignment.
            $school=$this->one("SELECT school_id,school_name FROM schools WHERE school_id=? AND admin_status='active' FOR UPDATE",[$schoolId]);
            if(!$school)throw new DomainException('School not available',404);
            $person=$this->person($id,true);
            if($person['completed_at']!==null||$this->membership($id))throw new DomainException('School setup is already complete',403);
            $pending=$this->pending($id);
            if($pending) {
                if($pending['school_id']!==$schoolId)throw new DomainException('Your existing school access request is pending',422);
                return ['claim_id'=>$pending['claim_id'],'school_id'=>$schoolId,'school_name'=>$school['school_name'],'claim_status'=>'pending'];
            }
            if($this->one("SELECT user_id FROM school_memberships WHERE school_id=? AND status='active' FOR UPDATE",[$schoolId]))throw new DomainException('This school is already claimed',409);
            if($this->one("SELECT claim_id FROM school_claim_requests WHERE school_id=? AND user_id=?",[$schoolId,$id]))throw new DomainException('Please contact Staffroom about your previous request',422);
            $claim='CLM-'.bin2hex(random_bytes(16));
            $this->q("INSERT INTO school_claim_requests(claim_id,school_id,user_id,submitted_name,administrator_position) VALUES(?,?,?,?,?)",[$claim,$schoolId,$id,$person['full_name'],$position]);
            return ['claim_id'=>$claim,'school_id'=>$schoolId,'school_name'=>$school['school_name'],'claim_status'=>'pending'];
        });
    }
    private function result($id,$schoolId) {
        $school=$this->one("SELECT school_id,school_name,school_type,country,state,lga,address,email,phone,logo_url,setup_completed FROM schools WHERE school_id=? AND admin_status='active'",[$schoolId]);
        if(!$school)throw new DomainException('School not available',403);
        return ['school_profile'=>$school,'setup_completed'=>true,'user'=>['user_id'=>$id,'role'=>'school','roles'=>['user','school'],'school_id'=>$schoolId,'school_onboarding'=>null,'setup_completed'=>true,'onboarding_required'=>false]];
    }
    public function create($id,$data) {
        $name=$this->required($data,'school_name',255);
        $type=$this->required($data,'school_type',100);
        if(!in_array($type,['private','public','international'],true))throw new DomainException('Invalid school type',422);
        $country=$this->required($data,'country',100);
        $state=$this->required($data,'state',100);
        $city=$this->required($data,'lga',100);
        $address=$this->required($data,'address',255);
        $phone=$this->required($data,'phone',50);
        if(!preg_match('/[0-9]/',$phone))throw new DomainException('Invalid school phone',422);
        $position=$this->required($data,'administrator_role',120);
        return $this->tx(function()use($id,$data,$name,$type,$country,$state,$city,$address,$phone,$position){
            $person=$this->person($id,true);
            // Lost response/retry: return the existing committed school, never create again.
            if($person['completed_at']!==null) {
                $member=$this->membership($id);
                if($member && $member['school_id']===$person['completed_school_id'])return $this->result($id,$member['school_id']);
                throw new DomainException('School setup is already complete',403);
            }
            $this->requireSearch($person,$id);
            $email=$data['email']??$person['email'];
            if(!is_string($email)||strlen($email)>255||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Invalid school email',422);
            // Recheck the institution on the server, including inactive records.
            $duplicate=$this->one("SELECT school_id FROM schools WHERE LOWER(TRIM(email))=LOWER(TRIM(?)) OR (LOWER(TRIM(school_name))=LOWER(TRIM(?)) AND LOWER(TRIM(country))=LOWER(TRIM(?)) AND LOWER(TRIM(state))=LOWER(TRIM(?)) AND LOWER(TRIM(lga))=LOWER(TRIM(?))) LIMIT 1 FOR UPDATE",[$email,$name,$country,$state,$city]);
            if($duplicate)throw new DomainException('An existing school matches these details. Search for it or contact Staffroom.',409);
            $school='SCH-'.bin2hex(random_bytes(16)); $profile=hash('sha256',random_bytes(32));
            $this->q("INSERT INTO schools(school_id,profile_id,school_name,school_type,email,phone,country,state,lga,address,verification_status,is_verified,setup_completed) VALUES(?,?,?,?,?,?,?,?,?,?,'unverified',0,1)",[$school,$profile,$name,$type,trim($email),$phone,$country,$state,$city,$address]);
            $this->q("INSERT INTO school_memberships(school_id,user_id,assigned_by,administrator_position) VALUES(?,?,?,?)",[$school,$id,$id,$position]);
            $this->q("UPDATE school_onboarding_intents SET completed_at=UTC_TIMESTAMP(),completed_school_id=? WHERE user_id=?",[$school,$id]);
            return $this->result($id,$school);
        });
    }
}
