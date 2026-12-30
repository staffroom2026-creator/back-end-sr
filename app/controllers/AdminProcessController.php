<?php
require_once __DIR__.'/../helpers/MailHelper.php';
require_once __DIR__.'/../models/InternalAdminAccess.php';
require_once __DIR__.'/../models/AdminProcess.php';
require_once __DIR__.'/../models/AdminReversal.php';
require_once dirname(__DIR__,2).'/config/database.php';
class AdminProcessController extends Controller {
    private $user;private $profile;private $access;
    public function __construct(){
        $this->user=AuthMiddleware::$user?:AuthMiddleware::authenticate();
        $this->access=new InternalAdminAccess();$this->profile=$this->access->profile($this->user->user_id);
        if($this->user->role!=='police'||!$this->profile||$this->profile->status!=='active')ResponseHelper::error('Forbidden',403);
    }
    private function super(){if($this->profile->admin_role!=='Super Admin')ResponseHelper::error('Forbidden: Super Admin required',403);}
    private function run($fn){try{ResponseHelper::success('Success',$fn());}catch(DomainException $e){ResponseHelper::error($e->getMessage(),422);}catch(Throwable $e){error_log('Process operation failed: '.get_class($e));ResponseHelper::error('Operation unavailable',500);}}
    public function observe(){
        $data=$this->getData(true);
        if(!is_array($data)||!empty($data['__invalid_json']))ResponseHelper::error('Invalid request',400);
        $this->run(fn()=>AdminProcess::observe(DatabaseConnection::get(),$this->user->user_id,$data['events']??null));
    }
    public function listing(){
        $permissions=$this->access->effective($this->user->user_id,$this->profile->admin_role);
        if(empty($permissions['reports']['view']))ResponseHelper::error('Forbidden',403);
        $this->run(fn()=>AdminProcess::listing(DatabaseConnection::get(),$_GET['search']??'',$_GET['page']??1));
    }
    public function impact($id){$this->super();$this->run(fn()=>(new AdminReversal())->impact($id));}
    public function challenge($id){$this->super();$this->run(fn()=>(new AdminReversal())->challenge($id,$this->user->user_id));}
    public function reverse($id){$this->super();$d=$this->getData(true);if(!is_array($d)||!empty($d['__invalid_json']))ResponseHelper::error('Invalid request',400);$this->run(fn()=>(new AdminReversal())->reverse($id,$this->user->user_id,$d['challenge_id']??null,$d['code']??null));}
}
