<?php
// Synthetic-only loopback HTTP integration. No real SMTP or deployed API.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='http://127.0.0.1:18767')throw new RuntimeException('Loopback fixture only');
require_once __DIR__.'/../app/config/config.php';
if(DB_NAME!=='lkwxtmwn_staffroom_test'||MAIL_HOST!=='127.0.0.1'||MAIL_PORT!==1)throw new RuntimeException('Wrong DB or mail configuration');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../app/helpers/JWT.php';
require_once __DIR__.'/../app/models/InternalAdminAccess.php';
$db=DatabaseConnection::get();
if($db->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong fixture');
function q($sql,$params=[]){global $db;$s=$db->prepare($sql);$s->execute($params);return $s;}
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS: $msg\n";}
function call($path,$token=null,$method='GET',$body=null){global $argv;$h=curl_init($argv[1].$path);$headers=['Content-Type: application/json'];if($token)$headers[]='Authorization: Bearer '.$token;curl_setopt_array($h,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>15]);if($body!==null)curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($body));$raw=curl_exec($h);$code=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);return [$code,json_decode($raw,true)];}
function token($user){return JWT::encode(['user_id'=>$user,'exp'=>time()+600],JWT_SECRET_KEY,'HS256');}
function data($path,$tok,$msg){[$code,$body]=call($path,$tok);if($code!==200)echo "HTTP $code for fixture endpoint\n";check($code===200&&is_array($body['data']??null),$msg);return $body['data'];}
function summary($tok,$query=''){return data('/api/internal-admin/admins?include_invitations=1&per_page=10'.$query,$tok,'Roster endpoint returns data');}
function counts($result,$expected,$msg){$actual=$result['summary']??null;check($actual===$expected,$msg);}
$actor=q("SELECT u.user_id FROM initkey u JOIN internal_admin_profiles p ON p.user_id=u.user_id WHERE u.role='police' AND u.email LIKE '%@example.invalid' AND u.email_verified_at IS NOT NULL AND p.admin_role='Super Admin' AND p.status='active' AND u.status='active' AND u.active=1 LIMIT 1")->fetchColumn();
if(!$actor)throw new RuntimeException('Synthetic Super Admin missing');
$tok=token($actor);$tag=bin2hex(random_bytes(5));
$baseline=summary($tok)['summary'];
check(is_int($baseline['total_admins'])&&array_sum([$baseline['active_admins'],$baseline['pending_invitations'],$baseline['suspended_admins']])===$baseline['total_admins'],'Authoritative summary has integers and sum invariant');
$password='Synthetic!NewPassword9';$temp='FixtureTemp123';
function actor($id,$profileStatus='active',$userStatus='active',$active=1,$role='Operations Admin'){global $actor,$password;
  $email=$id.'@example.invalid';
  q("INSERT INTO initkey(user_id,first_name,last_name,terms,full_name,name,email,password,role,status,active,email_verified_at) VALUES(?,?,?,'1',?,?,?,?,'police',?,?,UTC_TIMESTAMP())",[$id,'Fixture','Roster','Fixture Roster '.$id,'Fixture Roster '.$id,$email,password_hash($password,PASSWORD_DEFAULT),$userStatus,$active]);
  q("INSERT INTO internal_admin_profiles(user_id,admin_role,status,created_by) VALUES(?,?,?,?)",[$id,$role,$profileStatus,$actor]);
  return $email;
}
$activeIds=[];for($i=0;$i<12;$i++){$id='USR-roster-'.$tag.'-'.$i;actor($id);$activeIds[]=$id;}
$suspended='USR-roster-'.$tag.'-suspended';actor($suspended,'suspended');
$accountSuspended='USR-roster-'.$tag.'-account-suspended';actor($accountSuspended,'active','suspended',0);
actor('USR-roster-'.$tag.'-revoked','revoked');
actor('USR-roster-'.$tag.'-inactive','active','inactive',0);
$access=new InternalAdminAccess($db);$role=$access->role('Operations Admin');
function inviteRow($id,$email,$state='pending',$hours=2,$attempts=0,$hasTemp=true,$delivery='sent',$accepted=null){global $actor,$role,$temp;
    $link=bin2hex(random_bytes(32));
    q("INSERT INTO internal_admin_invitations(invitation_id,first_name,last_name,email,admin_role,permissions,token_hash,temporary_password_hash,expires_at,invited_by,status,activation_attempts,delivery_status,accepted_by) VALUES(?,?,?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL ".(int)$hours." HOUR),?,?,?,?,?)",[$id,'Fixture','Invite',$email,$role['role_name'],json_encode($role['permissions']),hash('sha256',$link),$hasTemp?password_hash($temp,PASSWORD_DEFAULT):null,$actor,$state,$attempts,$delivery,$accepted]);
    return $link;
}
$email='roster-invite-'.$tag.'@example.invalid';$id='INV-roster-'.$tag;$link=inviteRow($id,$email,'pending',2,0,true,'failed');
$expired='INV-expired-'.$tag;inviteRow($expired,'expired-'.$tag.'@example.invalid','pending',-2);
$exhausted='INV-exhausted-'.$tag;inviteRow($exhausted,'exhausted-'.$tag.'@example.invalid','pending',2,5);
$revoked='INV-revoked-'.$tag;inviteRow($revoked,'revoked-'.$tag.'@example.invalid','revoked');
$accepted='INV-accepted-'.$tag;inviteRow($accepted,$activeIds[0].'@example.invalid','accepted',2,0,false,'sent',$activeIds[0]);
$duplicateAccount='INV-account-'.$tag;inviteRow($duplicateAccount,$activeIds[1].'@example.invalid');
$expected=['total_admins'=>$baseline['total_admins']+15,'active_admins'=>$baseline['active_admins']+12,'pending_invitations'=>$baseline['pending_invitations']+1,'suspended_admins'=>$baseline['suspended_admins']+2];
$first=summary($tok);counts($first,$expected,'Counts respect current account/profile, failed-mail usable invite, and expired/revoked/accepted exclusions');
check(count($first['roster'])===10&&$first['pagination']['total']===$expected['total_admins'],'Combined page size is 10 and global total exact');
$second=summary($tok,'&page=2');counts($second,$expected,'Page 2 summary unchanged');
check(!array_intersect(array_column($first['roster'],'admin_id'),array_column($second['roster'],'admin_id')),'Roster pages do not duplicate records');
$pending=summary($tok,'&status=Pending');counts($pending,$expected,'Pending filter does not change global summary');
check($pending['pagination']['total']===$expected['pending_invitations']&&count($pending['admins'])===0&&count($pending['invitations'])<=10,'Pending page contains only valid invitations');
$filtered=summary($tok,'&search='.rawurlencode($tag).'&status=Suspended');counts($filtered,$expected,'Search/status filters preserve global counts');
check($filtered['pagination']['total']===2&&count($filtered['roster'])===2,'Filtered roster shows two genuine suspensions');
$legacy=data('/api/internal-admin/admins?per_page=4',$tok,'Old admin-only API remains usable');counts($legacy,$expected,'Legacy listing receives summary');
check(count($legacy['admins'])===4&&count($legacy['invitations'])===0,'Legacy admin-only list does not append invite rows');
$history=data('/api/internal-admin/admins/invitations',$tok,'Invitation history remains accessible');
$byId=array_column($history,'status','invitation_id');
check(($byId[$expired]??null)==='expired'&&($byId[$accepted]??null)==='accepted'&&($byId[$revoked]??null)==='revoked'&&($byId[$exhausted]??null)==='unavailable'&&($byId[$duplicateAccount]??null)==='unavailable','Expired/accepted/revoked/unavailable history distinguished');
check(($byId[$id]??null)==='pending','Failed delivery still valid pending with usable token');
[$code,$body]=call('/api/internal-admin/invitations/accept',null,'POST',['token'=>$link,'temporary_password'=>$temp,'password'=>$password]);check($code===201,'Actual invitation activation succeeds without mail');
$expected['pending_invitations']--;$expected['active_admins']++;
counts(summary($tok),$expected,'Activation converts pending to active without changing total');
$history=data('/api/internal-admin/admins/invitations',$tok,'Invitation history returned after acceptance');
check((array_column($history,'status','invitation_id')[$id]??null)==='accepted','Accepted invitation remains in history but not pending');
[$code]=call('/api/internal-admin/admins/'.rawurlencode($activeIds[0]).'/status',$tok,'PATCH',['status'=>'suspended','reason'=>'Synthetic roster test']);check($code===200,'Actual admin suspension succeeds');
$expected['active_admins']--;$expected['suspended_admins']++;counts(summary($tok),$expected,'Suspension moves active to suspended');
[$code]=call('/api/internal-admin/admins/'.rawurlencode($activeIds[0]).'/status',$tok,'PATCH',['status'=>'active','reason'=>'Synthetic roster test']);check($code===200,'Actual reactivation succeeds');
$expected['active_admins']++;$expected['suspended_admins']--;counts(summary($tok),$expected,'Reactivation reverses status counts');
[$code]=call('/api/internal-admin/admins/'.rawurlencode($activeIds[0]).'/status',$tok,'PATCH',['status'=>'revoked','reason'=>'Synthetic roster test']);check($code===200,'Actual admin revoke succeeds');
$expected['active_admins']--;$expected['total_admins']--;counts(summary($tok),$expected,'Revocation leaves current roster');
[$code]=call('/api/internal-admin/admins?include_invitations=1',token($activeIds[1]));check($code===403,'Non-super admin cannot access summary/directory');
echo "Synthetic admin roster HTTP smoke passed.\n";
