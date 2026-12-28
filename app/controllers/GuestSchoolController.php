<?php
require_once __DIR__.'/../helpers/JWT.php';
require_once __DIR__.'/../helpers/MailHelper.php';
require_once __DIR__.'/../models/ManagedRecruitment.php';
require_once dirname(__DIR__,2).'/config/database.php';
class GuestSchoolController extends Controller {
    private $service;
    private const BROWSER='sr_guest_browser';
    private const SESSION='sr_guest_session';
    public function __construct(){header('Cache-Control: no-store, private, max-age=0');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');$this->service=new ManagedRecruitment();}
    private function method($verb){if(($_SERVER['REQUEST_METHOD']??'')!==$verb)ResponseHelper::error('Method not allowed',405);}
    private function body(){ $this->method('POST');$d=$this->getData(true);if(!is_array($d)||!empty($d['__invalid_json']))ResponseHelper::error('Invalid request',400);return $d;}
    private function cookie($name,$value,$exp){setcookie($name,$value,['expires'=>$exp,'path'=>'/api/guest-school','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);}
    private function getBrowser($create=false){
        $b=$_COOKIE[self::BROWSER]??'';
        if(!preg_match('/^[a-f0-9]{64}$/D',$b)&&$create){$b=bin2hex(random_bytes(32));$this->cookie(self::BROWSER,$b,time()+1800);}
        return $b;
    }
    private function session(){try{return $this->service->session($_COOKIE[self::SESSION]??'', $this->getBrowser());}catch(DomainException $e){ResponseHelper::error('Secure session expired or unavailable',401);}catch(Throwable $e){ResponseHelper::error('Guest access unavailable',503);}}
    private function run($fn,$status=200){try{ResponseHelper::success('Success',$fn(),$status);}catch(DomainException $e){ResponseHelper::error($e->getMessage(),422);}catch(Throwable $e){error_log('Guest access operation failed: '.get_class($e));ResponseHelper::error('Guest access unavailable',503);}}
    public function challenge(){ $d=$this->body();RateLimitMiddleware::check('auth');$this->run(fn()=>$this->service->startOtp($d['token']??null,$this->getBrowser(true)));}
    public function verify(){ $d=$this->body();RateLimitMiddleware::check('auth');$this->run(function()use($d){$r=$this->service->verify($d['token']??null,$d['challenge_id']??null,$d['code']??null,$this->getBrowser());$this->cookie(self::SESSION,$r['jwt'],$r['expires_at']);$this->cookie(self::BROWSER,$this->getBrowser(),$r['expires_at']);return ['expires_at'=>$r['expires_at']];});}
    public function reissue(){ $d=$this->body();RateLimitMiddleware::check('auth');try{$this->service->reissue($d['token']??null);}catch(Throwable $e){}ResponseHelper::success('If eligible, a new access link will be emailed.',[]);}
    public function vacancies(){ $this->method('GET');$s=$this->session();$this->run(fn()=>$this->service->vacancies($s,$_GET['page']??1));}
    public function applicants($job){ $this->method('GET');$s=$this->session();$this->run(fn()=>$this->service->applicants($s,$job,$_GET['page']??1));}
    public function cv($job,$application){$this->method('GET');$s=$this->session();try{$path=$this->service->cv($s,$job,$application);header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="application-cv.'.strtolower(pathinfo($path,PATHINFO_EXTENSION)).'"');header('Content-Length: '.filesize($path));readfile($path);exit;}catch(DomainException $e){ResponseHelper::error('CV unavailable',404);}catch(Throwable $e){ResponseHelper::error('CV unavailable',503);}}
    public function logout(){ $this->method('POST');try{$s=$this->service->session($_COOKIE[self::SESSION]??'',$this->getBrowser());$this->service->logout($s);}catch(Throwable $e){}$this->cookie(self::SESSION,'',time()-3600);$this->cookie(self::BROWSER,'',time()-3600);ResponseHelper::success('Signed out',[]);}
}
