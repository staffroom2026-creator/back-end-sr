<?php
// Private loopback fixture only. Does not send actual email.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='http://127.0.0.1:18765')throw new RuntimeException('Loopback fixture only');
require_once __DIR__.'/../app/config/config.php';
if(DB_NAME!=='lkwxtmwn_staffroom_test'||MAIL_HOST!=='127.0.0.1'||MAIL_PORT!==1)throw new RuntimeException('Wrong DB or mail config');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../app/helpers/JWT.php';
$db=DatabaseConnection::get();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='lkwxtmwn_staffroom_test')throw new RuntimeException('Wrong fixture');
$actor=$db->query("SELECT user_id FROM initkey WHERE role='police' AND email LIKE '%@example.invalid' AND email_verified_at IS NOT NULL LIMIT 1")->fetchColumn();
if(!$actor)throw new RuntimeException('No synthetic actor');
$token=JWT::encode(['user_id'=>$actor,'exp'=>time()+300],JWT_SECRET_KEY,'HS256');
$batch=$db->query("SELECT batch_id FROM job_batches WHERE reversed_at IS NULL LIMIT 1")->fetchColumn();
if(!$batch)throw new RuntimeException('No fixture batch');
function call($path,$method='GET',$body=null,$auth=true){global $token,$argv;$h=curl_init($argv[1].$path);$headers=['Content-Type: application/json'];if($auth)$headers[]='Authorization: Bearer '.$token;curl_setopt_array($h,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>12]);if($body!==null)curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($body));$raw=curl_exec($h);$code=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);return [$code,json_decode($raw,true)];}
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS: $msg\n";}
function role($r){global $db,$actor;$s=$db->prepare('UPDATE internal_admin_profiles SET admin_role=? WHERE user_id=?');$s->execute([$r,$actor]);}
try{
 role('Super Admin');
 [$code,$body]=call('/api/internal-admin/processes');check($code===200&&isset($body['data']['items']),'authenticated route process listing works');
 [$code,$body]=call('/api/internal-admin/process-reversals/'.$batch);check($code===200&&$body['data']['batch_id']===$batch,'authenticated exact batch preview route works');
 [$code,$body]=call('/api/internal-admin/managed-schools','POST',[]);check($code===422&&isset($body['process_id']),'validation failure HTTP response carries process ID');
 $st=$db->prepare("SELECT event_type FROM admin_process_events WHERE process_id=? ORDER BY event_id DESC LIMIT 1");$st->execute([$body['process_id']]);check($st->fetchColumn()==='failed','router response lifecycle writes failed event');
 [$code,$body]=call('/api/internal-admin/process-reversals/'.$batch,'GET',null,false);check($code===401,'unauthenticated reversal denied');
 role('Operations Admin');
 [$code,$body]=call('/api/internal-admin/process-reversals/'.$batch);check($code===403,'non-Super Admin impact route denied');
 [$code,$body]=call('/api/internal-admin/process-reversals/'.$batch.'/challenge','POST',[]);check($code===403&&isset($body['process_id']),'non-Super Admin challenge denied and audited');
 [$code,$body]=call('/api/internal-admin/process-reversals/'.$batch.'/confirm','POST',['challenge_id'=>'REV-fake','code'=>'123456']);check($code===403,'non-Super Admin confirm route denied');
 role('Super Admin');
 [$code,$body]=call('/AdminProcessController/reverse/'.$batch,'POST',['code'=>'123456']);check($code===404,'undeclared legacy reversal route denied');
}finally{role('Super Admin');}
echo "Actual loopback audit route tests passed.\n";
