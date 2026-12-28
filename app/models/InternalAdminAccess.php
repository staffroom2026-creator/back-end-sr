<?php
class InternalAdminAccess {
    private $db;
    private static $modules=['users','schools','jobs','applications','verification','reports','admins','settings','guest_access'];
    private static $actions=['view','create','edit','approve','delete'];
    public function __construct($db=null){$this->db=$db?:DatabaseConnection::get();$this->db->exec("SET time_zone='+00:00'");}
    private function q($s,$p=[]){$x=$this->db->prepare($s);$x->execute($p);return $x;}
    private function one($s,$p=[]){return $this->q($s,$p)->fetch(PDO::FETCH_OBJ);}
    private function all($s,$p=[]){return $this->q($s,$p)->fetchAll(PDO::FETCH_OBJ);}
    private function id($prefix){return $prefix.'-'.bin2hex(random_bytes(16));}
    public static function normalize($input,$full=false){
        $input=is_array($input)?$input:[];$out=[];foreach(self::$modules as $m){foreach(self::$actions as $a){$out[$m][$a]=$full||(($input[$m][$a]??false)===true);}}
        return $out;
    }
    public function role($name){
        $row=$this->one("SELECT role_name,permissions,is_system FROM internal_admin_roles WHERE role_name=?",[$name]);
        if(!$row)return null;
        return ['role_name'=>$row->role_name,'permissions'=>self::normalize(json_decode($row->permissions,true)?:[],$row->role_name==='Super Admin'),'is_system'=>(bool)$row->is_system];
    }
    public function roles(){return array_map(function($r){return $this->role($r->role_name);},$this->all('SELECT role_name FROM internal_admin_roles ORDER BY is_system DESC,role_name'));}
    public function saveRole($name,$permissions,$actor,$edit=false){
        $name=trim((string)$name);
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{1,49}$/D',$name))throw new DomainException('Role name must be between 2 and 50 characters');
        $current=$this->role($name);
        if($current&&$current['is_system'])throw new DomainException('System roles cannot be changed');
        if(($current!==null)!==$edit)throw new DomainException($edit?'Role not found':'Role already exists');
        $matrix=self::normalize(is_array($permissions)?$permissions:[]);
        // Staff access administration is reserved to the primary platform super admin.
        $matrix['admins']=array_fill_keys(self::$actions,false);
        if($edit)$this->q('UPDATE internal_admin_roles SET permissions=? WHERE role_name=?',[json_encode($matrix),$name]);
        else $this->q('INSERT INTO internal_admin_roles(role_name,permissions,created_by) VALUES(?,?,?)',[$name,json_encode($matrix),$actor]);
        return $this->role($name);
    }
    public function effective($user,$role){
        $r=$this->role($role);if(!$r)return self::normalize([]);
        $matrix=$r['permissions'];if($role==='Super Admin')return $matrix;
        // A custom role is the permission ceiling. Explicit restrictions on the user can only narrow it.
        foreach($this->all('SELECT module_name,permissions FROM internal_admin_permissions WHERE user_id=?',[$user]) as $row){
            if(!isset($matrix[$row->module_name]))continue;
            $over=json_decode($row->permissions,true);if(!is_array($over))continue;
            foreach(self::$actions as $a){if(array_key_exists($a,$over)){$matrix[$row->module_name][$a]=$r['is_system']?($over[$a]===true):($matrix[$row->module_name][$a]&&$over[$a]===true);}}
        }
        $matrix['admins']=array_fill_keys(self::$actions,false);return $matrix;
    }
    public function profile($user){return $this->one('SELECT user_id,admin_role,status FROM internal_admin_profiles WHERE user_id=?',[$user]);}
    private function baseOrigin(){
        $url=rtrim(function_exists('env')?env('GUEST_FRONTEND_ORIGIN',''):'','/');
        if(!preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]+)?$~D',$url))throw new RuntimeException('Invitation email origin is not configured');
        return $url;
    }
    private function invitationMail($row,$token,$temporary){
        $url=$this->baseOrigin().'/internal-admin/activate#'.$token;
        $html='<p>You have been invited to Staffroom Internal Admin.</p><p><a href="'.htmlspecialchars($url,ENT_QUOTES,'UTF-8').'">Activate your account</a></p><p>Temporary password: <strong>'.htmlspecialchars($temporary,ENT_QUOTES,'UTF-8').'</strong></p><p>Use it to activate and choose your own password within 72 hours. If unexpected, ignore this email.</p>';
        $ok=false;try{$ok=(bool)MailHelper::send($row->email,'Staffroom internal admin invitation',$html);}catch(Throwable $e){}
        $this->q('UPDATE internal_admin_invitations SET delivery_status=? WHERE invitation_id=?',[$ok?'sent':'failed',$row->invitation_id]);
        return $ok?'sent':'failed';
    }
    public function invite($data,$actor){
        $this->baseOrigin();
        $first=trim((string)($data['first_name']??''));$last=trim((string)($data['last_name']??''));$email=strtolower(trim((string)($data['email']??'')));$role=(string)($data['admin_role']??'');
        if(!$first||!$last||mb_strlen($first)>255||mb_strlen($last)>255||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>255)throw new DomainException('Valid admin name and email are required');
        $r=$this->role($role);if(!$r||$role==='Super Admin')throw new DomainException('Choose a valid non-super-admin role');
        $matrix=self::normalize($data['permissions']??$r['permissions']);
        foreach($matrix as $m=>&$actions)foreach($actions as $a=>&$allowed){$allowed=$allowed&&($r['permissions'][$m][$a]??false);}unset($allowed,$actions);
        $matrix['admins']=array_fill_keys(self::$actions,false);
        if($this->one('SELECT user_id FROM initkey WHERE email=?',[$email]))throw new DomainException('This email already has a user account; use the authorized account management process');
        if($this->one("SELECT invitation_id FROM internal_admin_invitations WHERE email=? AND status='pending' AND expires_at>UTC_TIMESTAMP()",[$email]))throw new DomainException('An active invitation already exists');
        $token=bin2hex(random_bytes(32));$temp=bin2hex(random_bytes(8));$id=$this->id('INV');
        $this->q("INSERT INTO internal_admin_invitations(invitation_id,first_name,last_name,email,admin_role,permissions,token_hash,temporary_password_hash,expires_at,invited_by) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 72 HOUR,?)",[$id,$first,$last,$email,$role,json_encode($matrix),hash('sha256',$token),password_hash($temp,PASSWORD_DEFAULT),$actor]);
        $row=(object)['email'=>$email,'invitation_id'=>$id];
        return ['invitation_id'=>$id,'delivery'=>$this->invitationMail($row,$token,$temp)];
    }
    public function resend($id){
        $this->baseOrigin();$row=$this->one("SELECT invitation_id,email FROM internal_admin_invitations WHERE invitation_id=? AND status='pending' AND updated_at<UTC_TIMESTAMP()-INTERVAL 60 SECOND",[$id]);
        if(!$row)throw new DomainException('Invitation unavailable or resend too soon');
        $token=bin2hex(random_bytes(32));$temp=bin2hex(random_bytes(8));
        $changed=$this->q("UPDATE internal_admin_invitations SET token_hash=?,temporary_password_hash=?,activation_attempts=0,expires_at=UTC_TIMESTAMP()+INTERVAL 72 HOUR,delivery_status='pending' WHERE invitation_id=? AND status='pending' AND updated_at<UTC_TIMESTAMP()-INTERVAL 60 SECOND",[hash('sha256',$token),password_hash($temp,PASSWORD_DEFAULT),$id])->rowCount();
        if(!$changed)throw new DomainException('Invitation unavailable');return ['invitation_id'=>$id,'delivery'=>$this->invitationMail($row,$token,$temp)];
    }
    private function hashToken($token){if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Invalid invitation');return hash('sha256',$token);}
    public function invitation($token){
        $row=$this->one("SELECT email,first_name,admin_role FROM internal_admin_invitations WHERE token_hash=? AND status='pending' AND temporary_password_hash IS NOT NULL AND expires_at>UTC_TIMESTAMP() AND activation_attempts<5",[$this->hashToken($token)]);
        if(!$row)throw new DomainException('Invalid or expired invitation');return $row;
    }
    public function activate($token,$temporary,$password){
        $hash=$this->hashToken($token);
        if(!is_string($temporary)||strlen($temporary)>128||!is_string($password)||strlen($password)<12||strlen($password)>72||$password===$temporary)throw new DomainException('Use a new password of 12 to 72 characters');
        $this->db->beginTransaction();
        try{
            $i=$this->one("SELECT * FROM internal_admin_invitations WHERE token_hash=? AND status='pending' AND expires_at>UTC_TIMESTAMP() AND activation_attempts<5 FOR UPDATE",[$hash]);
            if(!$i||!$i->temporary_password_hash){$this->db->rollBack();throw new DomainException('Invalid or expired invitation');}
            $this->q('UPDATE internal_admin_invitations SET activation_attempts=activation_attempts+1 WHERE invitation_id=?',[$i->invitation_id]);
            if(!password_verify($temporary,$i->temporary_password_hash)){$this->db->commit();throw new DomainException('Invalid temporary password');}
            $role=$this->role($i->admin_role);
            if(!$role||$role['role_name']==='Super Admin'||$this->one('SELECT user_id FROM initkey WHERE email=?',[$i->email]))throw new DomainException('Invitation unavailable');
            $uid=$this->id('USR');$name=trim($i->first_name.' '.$i->last_name);
            $this->q("INSERT INTO initkey(user_id,first_name,last_name,terms,full_name,name,email,password,role,status,active,email_verified_at) VALUES(?,?,?,'1',?,?,?,?,'police','active',1,UTC_TIMESTAMP())",[$uid,$i->first_name,$i->last_name,$name,$name,$i->email,password_hash($password,PASSWORD_DEFAULT)]);
            $matrix=self::normalize(json_decode($i->permissions,true)?:[]);
            foreach($matrix as $m=>&$actions)foreach($actions as $a=>&$allowed)$allowed=$allowed&&($role['permissions'][$m][$a]??false);unset($allowed,$actions);
            $this->q("INSERT INTO internal_admin_profiles(user_id,admin_role,permissions,status,created_by) VALUES(?,?,?,'active',?)",[$uid,$i->admin_role,json_encode($matrix),$i->invited_by]);
            foreach($matrix as $m=>$actions)$this->q("INSERT INTO internal_admin_permissions(permission_id,user_id,module_name,permissions) VALUES(?,?,?,?)",[$this->id('PRM'),$uid,$m,json_encode($actions)]);
            $this->q("UPDATE internal_admin_invitations SET status='accepted',accepted_by=?,temporary_password_hash=NULL WHERE invitation_id=?",[$uid,$i->invitation_id]);
            $this->db->commit();return ['user_id'=>$uid,'email'=>$i->email];
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function setRole($user,$role){
        $r=$this->role($role);$profile=$this->profile($user);
        if(!$profile||$profile->admin_role==='Super Admin'||!$r||$role==='Super Admin')throw new DomainException('Role change is not permitted');
        $this->db->beginTransaction();try{
            $this->q('UPDATE internal_admin_profiles SET admin_role=?,permissions=NULL WHERE user_id=?',[$role,$user]);
            $this->q('DELETE FROM internal_admin_permissions WHERE user_id=?',[$user]);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        return ['user_id'=>$user,'role'=>$role];
    }
}
