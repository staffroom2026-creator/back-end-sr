<?php
// Synthetic-only test. Never loads production config or sends real mail.
if(($argv[1]??'')!=='sr_managed_fixture_1228') throw new RuntimeException('Synthetic fixture only');
$db=new PDO('mysql:host=127.0.0.1;dbname=sr_managed_fixture_1228;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("SET time_zone='+00:00'");
require_once __DIR__.'/../app/helpers/JWT.php';
require_once __DIR__.'/../app/models/ManagedRecruitment.php';
require_once __DIR__.'/../app/models/InternalAdminAccess.php';
function env($key,$default=''){return $key==='GUEST_FRONTEND_ORIGIN'?'https://fixture.example.invalid':$default;}
class MailHelper { public static $messages=[];public static function send($to,$subject,$body){self::$messages[]=compact('to','subject','body');return true;} }
function check($v,$m){if(!$v)throw new RuntimeException('FAIL: '.$m);echo "PASS: $m\n";}
function rejects($fn,$m){try{$fn();}catch(DomainException $e){check(true,$m);return;}throw new RuntimeException('FAIL: '.$m);}
$tag=bin2hex(random_bytes(4));$actor='test-operator';$role='Fixture '.$tag;
$access=new InternalAdminAccess($db);
$r=$access->saveRole($role,['schools'=>['view'=>true,'create'=>true],'jobs'=>['view'=>true,'create'=>true,'approve'=>true],'guest_access'=>['create'=>true,'edit'=>true],'admins'=>['create'=>true]],$actor);
check($r['permissions']['jobs']['approve']&&!$r['permissions']['admins']['create'],'custom role cannot grant staff administration');
$invite=$access->invite(['first_name'=>'Synthetic','last_name'=>'Admin','email'=>'admin-'.$tag.'@example.invalid','admin_role'=>$role,'permissions'=>$r['permissions']],$actor);
check($invite['delivery']==='sent'&&count(MailHelper::$messages)===1,'invitation sends mock email');
$msg=MailHelper::$messages[0]['body'];preg_match('/#([a-f0-9]{64})/',$msg,$token);preg_match('/password: <strong>([^<]+)<\/strong>/',$msg,$temporary);
check($access->invitation($token[1])->email==='admin-'.$tag.'@example.invalid','activation resolves exact invitation');
rejects(fn()=>$access->activate($token[1],'wrong-password','new-synthetic-password-'.$tag),'wrong temporary password rejected');
$user=$access->activate($token[1],$temporary[1],'new-synthetic-password-'.$tag);
check($access->effective($user['user_id'],$role)['jobs']['create'],'invited permissions applied to actual account');
rejects(fn()=>$access->activate($token[1],$temporary[1],'another-pass-'.$tag),'activation token single use');
$access->saveRole($role,['schools'=>['view'=>true]],$actor,true);
check(!$access->effective($user['user_id'],$role)['jobs']['create'],'role reduction overrides previous grant');
$emails=[];$mailer=function($to,$subject,$html)use(&$emails){$emails[]=compact('to','subject','html');return true;};
$m=new ManagedRecruitment($db,str_repeat('z',64),$mailer,'https://fixture.example.invalid');
$details=['school_name'=>'Fixture A '.$tag,'school_type'=>'secondary','email'=>'a-'.$tag.'@example.invalid','country'=>'Nigeria','state'=>'Edo','lga'=>'Benin','address'=>'Synthetic address','authority_confirmed'=>true];
$a=$m->createSchool($details,$actor);
$b=$m->createSchool(array_merge($details,['school_name'=>'Fixture B '.$tag,'email'=>'b-'.$tag.'@example.invalid']),$actor);
check($db->query("SELECT COUNT(*) FROM school_memberships WHERE school_id=".$db->quote($a['school_id']))->fetchColumn()==0,'independent school creates no administrator');
rejects(fn()=>$m->createSchool($details,$actor),'duplicate institution name and location blocked');
$job=['title'=>'Synthetic Maths','description'=>'Fictional test vacancy','role_type'=>'Mathematics','employment_type'=>'full-time','location'=>'Benin','application_deadline'=>gmdate('Y-m-d',time()+86400*30)];
$req=['school_id'=>$a['school_id'],'request_key'=>bin2hex(random_bytes(16)),'authority_confirmed'=>true,'jobs'=>[$job,array_merge($job,['title'=>'Synthetic Science'])]];
$batch=$m->publish($req,$actor,true);
check(count($batch['job_ids'])===2&&$batch['delivery']==='sent'&&count($emails)===1,'one batch publishes 2 jobs and sends one email');
check($db->query("SELECT status FROM jobs WHERE job_id=".$db->quote($batch['job_ids'][0]))->fetchColumn()==='open','published Type B vacancy is open to existing teacher application route');
$again=$m->publish($req,$actor,true);
check($again['duplicate']&&$again['batch_id']===$batch['batch_id']&&count($emails)===1,'duplicate submission does not duplicate jobs/emails');
$second=$m->publish(array_merge($req,['school_id'=>$b['school_id'],'request_key'=>bin2hex(random_bytes(16)),'jobs'=>[$job]]),$actor,true);
check($second['delivery']==='sent','second school separate batch');
preg_match('/#([a-f0-9]{64})/',$emails[0]['html'],$match);$link=$match[1];$browser=bin2hex(random_bytes(32));$other=bin2hex(random_bytes(32));
$challenge=$m->startOtp($link,$browser);preg_match('/<strong>(\d{6})<\/strong>/',$emails[2]['html'],$code);
check($emails[2]['to']===$a['email'],'OTP sent only to designated school email');
rejects(fn()=>$m->verify($link,$challenge['challenge_id'],$code[1],$other),'different browser cannot redeem challenge');
rejects(fn()=>$m->verify($link,$challenge['challenge_id'],'000000',$browser),'wrong OTP blocked');
$session=$m->verify($link,$challenge['challenge_id'],$code[1],$browser);
check($session['expires_at']-time()<=600&&$session['expires_at']-time()>590,'absolute ten minute session');
rejects(fn()=>$m->verify($link,$challenge['challenge_id'],$code[1],$browser),'OTP and link consumed after success');
rejects(fn()=>$m->session($session['jwt'],$other),'stolen JWT without browser cookie rejected');
$ss=$m->session($session['jwt'],$browser);
$vacancies=$m->vacancies($ss);check($vacancies['total']===2&&count($vacancies['jobs'])===2&&(int)$vacancies['jobs'][0]->applicant_count===0,'school can see two zero-applicant vacancies only');
rejects(fn()=>$m->applicants($ss,$second['job_ids'][0]),'cross-school applicants denied');
$aid='APP-'.$tag;
$stmt=$db->prepare("INSERT INTO applications(application_id,job_id,teacher_id,status) VALUES(?,?,?,'submitted')");
$stmt->execute([$aid,$batch['job_ids'][0],'test-replacement']);
check($m->applicants($ss,$batch['job_ids'][0])['total']===1,'school sees applicant only on corresponding vacancy');
check($m->applicants($ss,$batch['job_ids'][1])['total']===0,'second vacancy remains separate');
rejects(fn()=>$m->cv($ss,$second['job_ids'][0],$aid),'cross-school CV denied');
$db->prepare("UPDATE guest_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id=?")->execute([$ss['sid']]);
rejects(fn()=>$m->session($session['jwt'],$browser),'database expiry invalidates even otherwise valid JWT');
$db->prepare("UPDATE guest_email_deliveries SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE grant_id=?")->execute([$session['grant']]);
check($m->reissue($link)==='sent','expired consumed link can request new email only');
preg_match('/#([a-f0-9]{64})/',$emails[count($emails)-1]['html'],$newLink);
check($newLink[1]!==$link,'replacement link differs');
rejects(fn()=>$m->startOtp($link,$browser),'old link cannot restore access');
$m->revoke($a['school_id']);rejects(fn()=>$m->startOtp($newLink[1],$browser),'revocation blocks replacement link');
check((int)$db->query("SELECT COUNT(*) FROM jobs WHERE school_id=".$db->quote($a['school_id']))->fetchColumn()===2,'revocation preserves school jobs');
class Database {
    private $p;private $stmt;
    public function __construct(){global $db;$this->p=$db;}
    public function query($sql){$this->stmt=$this->p->prepare($sql);}
    public function bind($k,$v,$t=null){$this->stmt->bindValue($k,$v,$t??($v===null?PDO::PARAM_NULL:(is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR)));}
    public function execute(){return $this->stmt->execute();}
    public function single(){$this->execute();return $this->stmt->fetch(PDO::FETCH_OBJ);}
    public function resultSet(){$this->execute();return $this->stmt->fetchAll(PDO::FETCH_OBJ);}
    public function rowCount(){return $this->stmt->rowCount();}
    public function beginTransaction(){return $this->p->beginTransaction();}
    public function commit(){return $this->p->commit();}
    public function rollBack(){if($this->p->inTransaction())return $this->p->rollBack();return false;}
}
require_once __DIR__.'/../app/models/User.php';
$users=new User();$before=(int)$db->query("SELECT COUNT(*) FROM schools")->fetchColumn();
$claim=$users->register_sch(['role'=>'school','email'=>$b['email'],'full_name'=>$b['school_name'],'phone'=>'12345678','terms'=>1,'password'=>'SyntheticTestPassword!1']);
check(is_array($claim),'existing school contact can register independently');
check($users->findById($claim['user_id'])->role==='user' && !$users->findById($claim['user_id'])->school_id,'registration alone does not assign existing school authority');
check((int)$db->query("SELECT COUNT(*) FROM schools")->fetchColumn()===$before,'matching signup does not duplicate institution');
check(count($m->claims($b['school_id']))===0,'unverified claimant not exposed to review');
$db->prepare("UPDATE initkey SET status='active',email_verified_at=UTC_TIMESTAMP() WHERE user_id=?")->execute([$claim['user_id']]);
check(count($m->claims($b['school_id']))===1,'verified claimant available for staff authority review');
check((new SchoolMembership())->assign($b['school_id'],$b['email'],$actor),'authorized membership assignment completes school claim');
check($users->findById($claim['user_id'])->school_id===$b['school_id'],'converted user obtains original independent school');
check((int)$db->query("SELECT COUNT(*) FROM jobs WHERE school_id=".$db->quote($b['school_id']))->fetchColumn()===1,'conversion preserves original vacancy');
check($db->query("SELECT status FROM school_guest_grants WHERE school_id=".$db->quote($b['school_id']))->fetchColumn()==='revoked','conversion permanently revokes guest grant');
echo "Synthetic managed recruitment smoke passed.\n";
