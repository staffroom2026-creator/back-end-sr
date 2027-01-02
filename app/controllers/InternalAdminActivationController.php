<?php
require_once __DIR__.'/../models/InternalAdminAccess.php';
require_once dirname(__DIR__,2).'/config/database.php';
class InternalAdminActivationController extends Controller {
    private function input(){if(($_SERVER['REQUEST_METHOD']??'')!=='POST')ResponseHelper::error('Method not allowed',405);header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');RateLimitMiddleware::check('auth');$d=$this->getData(true);if(!is_array($d)||!empty($d['__invalid_json']))ResponseHelper::error('Invalid request',400);return $d;}
    public function inspect(){ $d=$this->input();try{ResponseHelper::success('Invitation found',(new InternalAdminAccess())->invitation($d['token']??null));}catch(DomainException $e){ResponseHelper::error('Invitation invalid or expired',422);}catch(Throwable $e){ResponseHelper::error('Activation unavailable',503);}}
    public function activate(){ $d=$this->input();try{ResponseHelper::success('Activation successful',(new InternalAdminAccess())->activate($d['token']??null,$d['temporary_password']??null,$d['password']??null),201);}catch(DomainException $e){ResponseHelper::error($e->getMessage(),422);}catch(Throwable $e){ResponseHelper::error('Activation unavailable',503);}}
}
