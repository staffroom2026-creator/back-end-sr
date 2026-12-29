<?php
require_once __DIR__.'/../models/SchoolOnboarding.php';
class SchoolOnboardingController extends Controller
{
    private function body() {
        $data=$this->getData(true);
        if(!is_array($data)||!empty($data['__invalid_json']))ResponseHelper::error('Invalid request',400);
        return $data;
    }
    private function run($operation,$roles,$status=200) {
        $user=AuthMiddleware::authorize($roles);
        if(empty($user->email_verified_at))ResponseHelper::error('Verify your email before continuing',403);
        try { ResponseHelper::success('Success',$operation(new SchoolOnboarding(),$user->user_id),$status); }
        catch(DomainException $e) { ResponseHelper::error($e->getMessage(),$e->getCode() ?: 422); }
        catch(Throwable $e) { error_log('School onboarding operation failed: '.get_class($e));ResponseHelper::error('Unable to complete school setup. Please try again.',500); }
    }
    public function search() { $this->run(fn($service,$user)=>$service->search($user,$_GET['search']??''),['user']); }
    public function create() { $d=$this->body(); $this->run(fn($service,$user)=>$service->create($user,$d),['user','school'],201); }
    public function claim($schoolId) { $d=$this->body();$this->run(fn($service,$user)=>$service->claim($user,$schoolId,$d),['user'],202); }
}
