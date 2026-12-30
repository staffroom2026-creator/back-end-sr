<?php
// Only synthetic loopback fixture. Never uses deployed API or sends email.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='http://127.0.0.1:18766')throw new RuntimeException('Loopback fixture only');
require_once __DIR__.'/../app/config/config.php';
if(DB_NAME!=='lkwxtmwn_staffroom_test'||MAIL_HOST!=='127.0.0.1'||MAIL_PORT!==1)throw new RuntimeException('Wrong DB or mail config');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../app/helpers/JWT.php';
require_once __DIR__.'/../app/models/InternalAdminAccess.php';
$db=DatabaseConnection::get();
if($db->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong fixture');
function q($sql,$params=[]){global $db;$s=$db->prepare($sql);$s->execute($params);return $s;}
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS: $msg\n";}
function call($path,$token=null,$method='GET',$body=null){global $argv;$h=curl_init($argv[1].$path);$headers=['Content-Type: application/json'];if($token)$headers[]='Authorization: Bearer '.$token;curl_setopt_array($h,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>15]);if($body!==null)curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($body));$raw=curl_exec($h);$code=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);return [$code,json_decode($raw,true)];}
function token($user){return JWT::encode(['user_id'=>$user,'exp'=>time()+600],JWT_SECRET_KEY,'HS256');}
function data($path,$tok,$msg){[$code,$body]=call($path,$tok);check($code===200&&is_array($body['data']??null),$msg);return $body['data'];}
function denied($path,$tok,$msg,$method='GET',$body=null){[$code]=call($path,$tok,$method,$body);check($code===403,$msg);}
function fields($actual,$wanted,$msg){$keys=array_keys($actual);sort($keys);sort($wanted);check($keys===$wanted,$msg);}
$actor=q("SELECT user_id FROM initkey WHERE role='police' AND email LIKE '%@example.invalid' AND email_verified_at IS NOT NULL AND user_id IN (SELECT user_id FROM internal_admin_profiles WHERE admin_role='Super Admin') LIMIT 1")->fetchColumn();
if(!$actor)throw new RuntimeException('Verified fictional Super Admin missing');
$tag=bin2hex(random_bytes(5));$password='Synthetic!NewPassword9';$temp='FixtureTemp123';
function createActor($role,$tag){global $actor,$password;$id='USR-'.$tag;$email=$tag.'@example.invalid';q("INSERT INTO initkey(user_id,first_name,last_name,terms,full_name,name,email,password,role,status,active,email_verified_at) VALUES(?,?,?,'1',?,?,?,?,'police','active',1,UTC_TIMESTAMP())",[$id,'Fixture','Admin','Fixture Admin','Fixture Admin',$email,password_hash($password,PASSWORD_DEFAULT)]);q("INSERT INTO internal_admin_profiles(user_id,admin_role,status,created_by) VALUES(?,?,'active',?)",[$id,$role,$actor]);return $id;}
$op=createActor('Operations Admin','ops-'.$tag);$ver=createActor('Verification Admin','ver-'.$tag);$sup=createActor('Support Admin','sup-'.$tag);
$tokens=['Super Admin'=>token($actor),'Operations Admin'=>token($op),'Verification Admin'=>token($ver),'Support Admin'=>token($sup)];
$school=q("SELECT school_id FROM schools WHERE email LIKE '%@example.invalid' LIMIT 1")->fetchColumn();
$job=q("SELECT j.job_id FROM jobs j JOIN schools s ON s.school_id=j.school_id WHERE s.email LIKE '%@example.invalid' LIMIT 1")->fetchColumn();
if(!$school||!$job)throw new RuntimeException('Synthetic school/job missing');
$teacher='USR-teacher-'.$tag;
q("INSERT INTO initkey(user_id,first_name,last_name,terms,full_name,name,email,password,role,status,active,email_verified_at) VALUES(?,?,?,'1',?,?,?,?,'teacher','active',1,UTC_TIMESTAMP())",[$teacher,'Fixture','Teacher','Fixture Teacher','Fixture Teacher','teacher-'.$tag.'@example.invalid',password_hash($password,PASSWORD_DEFAULT)]);
q("INSERT INTO applications(application_id,job_id,teacher_id,status) VALUES(?,?,?,'submitted')",['APP-'.$tag,$job,$teacher]);
$allStats=['total_teachers','total_schools','active_jobs','pending_reviews'];
foreach($tokens as $role=>$tok){
  $me=data('/api/internal-admin/me',$tok,$role.' access endpoint accepts verified actor');
  check($me['admin_role']===$role&&$me['is_super_admin']===($role==='Super Admin'),$role.' actual role returned');
  $o=data('/api/internal-admin/overview',$tok,$role.' overview accepts users.view');
  fields($o['stats'],$role==='Support Admin'?['total_teachers','total_schools']:$allStats,$role.' overview exact scoped metric keys');
  check(isset($o['job_summary'],$o['pending_jobs'])===($role!=='Support Admin'),$role.' job sections individually scoped');
  check(array_key_exists('recent_activity',$o)===($role==='Super Admin'),$role.' global audit activity Super-only');
  $quick=$o['quick_stats']??[];
  fields($quick,match($role){'Super Admin'=>['verification_requests','new_reports'],'Verification Admin'=>['verification_requests'],default=>['new_reports']},$role.' quick stats exact scoped keys');
  if($role==='Super Admin')data('/api/internal-admin/admins',$tok,'Super Admin directory remains available');
  else {denied('/api/internal-admin/admins',$tok,$role.' forbidden directory');denied('/api/internal-admin/admins/invitations',$tok,$role.' forbidden invitation directory');denied('/api/internal-admin/admins/invitations',$tok,$role.' forbidden new invitation','POST',[]);}
}
$st=$tokens['Support Admin'];
$schools=data('/api/internal-admin/schools',$st,'Support school list');
check(count($schools['schools'])>0&&!isset($schools['schools'][0]['active_jobs'],$schools['schools'][0]['closed_jobs'])&&isset($schools['schools'][0]['applications_count']),'School list omits unauthorized job counts');
$detail=data('/api/internal-admin/schools/'.rawurlencode($school),$st,'Support school details');
check(!array_key_exists('recent_jobs',$detail),'Support school details omit unauthorized nested jobs');
denied('/api/internal-admin/jobs',$st,'Support direct job route denied');
$matrix=['view'=>false,'create'=>false,'edit'=>false,'approve'=>false,'delete'=>false];
q("INSERT INTO internal_admin_permissions(permission_id,user_id,module_name,permissions) VALUES(?,?,?,?)",['PRM-app-'.$tag,$ver,'applications',json_encode($matrix)]);
$vt=$tokens['Verification Admin'];$td=data('/api/internal-admin/teachers/'.rawurlencode($teacher),$vt,'Teacher details remain visible with users.view');
check(!array_key_exists('recent_applications',$td),'Teacher details omit revoked nested applications');
denied('/api/internal-admin/teachers/'.rawurlencode($teacher).'/applications',$vt,'Revoked applications route denied');
$jd=data('/api/internal-admin/jobs/'.rawurlencode($job),$vt,'Job details remain visible');
check(!array_key_exists('application_count',$jd),'Job details omit revoked application count');
q("INSERT INTO internal_admin_permissions(permission_id,user_id,module_name,permissions) VALUES(?,?,?,?)",['PRM-user-'.$tag,$ver,'users',json_encode($matrix)]);
denied('/api/internal-admin/overview',$vt,'Revoked users.view denies overview');
denied('/api/internal-admin/teachers/'.rawurlencode($teacher),$vt,'Revoked users.view denies teacher details');
q("UPDATE internal_admin_profiles SET status='revoked' WHERE user_id=?",[$op]);
denied('/api/internal-admin/me',$tokens['Operations Admin'],'Revoked admin loses access');
denied('/api/internal-admin/overview',$tokens['Operations Admin'],'Revoked admin cannot reuse old token for overview');
$access=new InternalAdminAccess($db);$inviteToken=bin2hex(random_bytes(32));$email='activate-'.$tag.'@example.invalid';$iid='INV-'.$tag;
$role=$access->role('Operations Admin');
q("INSERT INTO internal_admin_invitations(invitation_id,first_name,last_name,email,admin_role,permissions,token_hash,temporary_password_hash,expires_at,invited_by) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 1 HOUR,?)",[$iid,'Activation','Fixture',$email,$role['role_name'],json_encode($role['permissions']),hash('sha256',$inviteToken),password_hash($temp,PASSWORD_DEFAULT),$actor]);
[$code,$b]=call('/api/internal-admin/invitations/inspect',null,'POST',['token'=>$inviteToken]);check($code===200&&($b['data']['email']??null)===$email,'Actual activation inspect returns designated fictional email');
[$code]=call('/api/internal-admin/invitations/accept',null,'POST',['token'=>$inviteToken,'temporary_password'=>'wrong','password'=>$password]);check($code===422,'Actual activation rejects wrong temporary password');
[$code,$b]=call('/api/internal-admin/invitations/accept',null,'POST',['token'=>$inviteToken,'temporary_password'=>$temp,'password'=>$password]);check($code===201&&!empty($b['data']['user_id']),'Actual activation accepts temp/new password and creates account');
[$code]=call('/api/internal-admin/invitations/inspect',null,'POST',['token'=>$inviteToken]);check($code===422,'Consumed invite cannot be reused');
[$code,$b]=call('/api/auth/login',null,'POST',['email'=>$email,'password'=>$password]);check($code===200&&!empty($b['data']['token'])&&$b['data']['user']['role']==='police','Actual new account login succeeds');
$activated=data('/api/internal-admin/me',$b['data']['token'],'Activated account access resolved from database');
check($activated['admin_role']==='Operations Admin'&&!$activated['is_super_admin'],'Activated account gets correct assigned role');
data('/api/internal-admin/overview',$b['data']['token'],'Activated Operations Admin reaches overview');
echo "Synthetic permission and activation HTTP smoke passed.\n";
