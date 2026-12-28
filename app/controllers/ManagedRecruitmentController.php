<?php
require_once __DIR__.'/../helpers/MailHelper.php';
require_once __DIR__.'/../helpers/JWT.php';
require_once __DIR__.'/../models/InternalAdminAccess.php';
require_once __DIR__.'/../models/ManagedRecruitment.php';
require_once dirname(__DIR__,2).'/config/database.php';
class ManagedRecruitmentController extends Controller {
    private $access; private $service; private $user; private $profile; private $permissions;
    public function __construct(){
        $this->access=new InternalAdminAccess();$this->service=new ManagedRecruitment();
        $this->user=AuthMiddleware::authenticate();
        if($this->user->role!=='police')ResponseHelper::error('Forbidden',403);
        $this->profile=$this->access->profile($this->user->user_id);
        if(!$this->profile||$this->profile->status!=='active')ResponseHelper::error('Forbidden',403);
        $this->permissions=$this->access->effective($this->user->user_id,$this->profile->admin_role);
    }
    private function has($module,$action){return !empty($this->permissions[$module][$action]);}
    private function guard($module,$action){if(!$this->has($module,$action))ResponseHelper::error('Forbidden: insufficient permission',403);}
    private function super(){if($this->profile->admin_role!=='Super Admin')ResponseHelper::error('Forbidden: Super Admin required',403);}
    private function method($verb){if(($_SERVER['REQUEST_METHOD']??'')!==$verb)ResponseHelper::error('Method not allowed',405);}
    private function body(){ $data=$this->getData(true);if(!is_array($data)||!empty($data['__invalid_json']))ResponseHelper::error('Invalid request',400);return $data; }
    private function run($fn,$status=200){try{ResponseHelper::success('Success',$fn(),$status);}catch(DomainException $e){ResponseHelper::error($e->getMessage(),422);}catch(Throwable $e){error_log('Managed recruitment operation failed: '.get_class($e));ResponseHelper::error('Operation failed. Check configuration or contact Staffroom.',500);}}
    public function me(){ $this->method('GET');$this->run(fn()=>['admin_role'=>$this->profile->admin_role,'permissions'=>$this->permissions,'is_super_admin'=>$this->profile->admin_role==='Super Admin']);}
    public function roles(){ $this->method('GET');$this->super();$this->run(fn()=>['roles'=>$this->access->roles()]);}
    public function createRole(){ $this->method('POST');$this->super();$d=$this->body();$this->run(fn()=>$this->access->saveRole($d['role_name']??'',$d['permissions']??[],$this->user->user_id),201);}
    public function editRole($name){ $this->method('PATCH');$this->super();$d=$this->body();$this->run(fn()=>$this->access->saveRole(rawurldecode($name),$d['permissions']??[],$this->user->user_id,true));}
    public function invite(){ $this->method('POST');$this->super();$d=$this->body();$this->run(fn()=>$this->access->invite($d,$this->user->user_id),201);}
    public function resend($id){ $this->method('POST');$this->super();$this->run(fn()=>$this->access->resend($id));}
    public function changeRole($id){ $this->method('PATCH');$this->super();$d=$this->body();$this->run(fn()=>$this->access->setRole($id,$d['admin_role']??''));}
    public function schools(){ $this->method('GET');$this->guard('schools','view');$this->run(fn()=>$this->service->schools($_GET['search']??'',$_GET['page']??1));}
    public function claims($schoolId){$this->method('GET');$this->guard('schools','edit');$this->run(fn()=>['claims'=>$this->service->claims($schoolId)]);}
    public function createSchool(){ $this->method('POST');$this->guard('schools','create');$d=$this->body();$this->run(fn()=>$this->service->createSchool($d,$this->user->user_id),201);}
    public function publish(){ $this->method('POST');$this->guard('jobs','create');$this->guard('jobs','approve');$this->guard('schools','view');$d=$this->body();$this->run(fn()=>$this->service->publish($d,$this->user->user_id,$this->has('guest_access','create')),201);}
    public function issue($schoolId){ $this->method('POST');$this->guard('guest_access','create');$d=$this->body();if(empty($d['authority_confirmed']))ResponseHelper::error('Confirm authorized school contact',422);$this->run(fn()=>['delivery'=>$this->service->issue($schoolId,$this->user->user_id,$d['batch_id']??null,$this->has('guest_access','edit'))]);}
    public function revoke($schoolId){ $this->method('DELETE');$this->guard('guest_access','edit');$this->run(fn()=>['revoked'=>$this->service->revoke($schoolId)]);}
}
