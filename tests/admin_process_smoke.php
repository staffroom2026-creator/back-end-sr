<?php
// Synthetic database only; no live SMTP or real recipient messages.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='lkwxtmwn_staffroom_test')throw new RuntimeException('Fixture only');
$cnf=parse_ini_file($argv[2],true);
$c=$cnf['client']??[];
$host=$c['host']??'localhost';
if(!in_array($host,['localhost','127.0.0.1'],true))throw new RuntimeException('Loopback fixture only');
$db=new PDO('mysql:host='.$host.';dbname=lkwxtmwn_staffroom_test;charset=utf8mb4',$c['user'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='lkwxtmwn_staffroom_test')throw new RuntimeException('Wrong database');
class DatabaseConnection {public static function get(){global $db;return $db;}}
require_once __DIR__.'/../app/models/AdminProcess.php';
require_once __DIR__.'/../app/models/AdminReversal.php';
require_once __DIR__.'/../app/models/ManagedRecruitment.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS: $msg\n";}
function rejects($fn,$msg){try{$fn();}catch(DomainException $e){check(true,$msg);return;}throw new RuntimeException('FAIL: '.$msg);}
function one($sql,$params=[]){global $db;$s=$db->prepare($sql);$s->execute($params);return $s->fetchColumn();}
function execq($sql,$params=[]){global $db;$s=$db->prepare($sql);$s->execute($params);}
$actor=one("SELECT user_id FROM initkey WHERE role='police' AND email LIKE '%@example.invalid' AND email_verified_at IS NOT NULL LIMIT 1");
check((bool)$actor,'verified fictional admin exists');
execq("INSERT INTO internal_admin_profiles(user_id,admin_role,status) VALUES(?,'Super Admin','active') ON DUPLICATE KEY UPDATE admin_role='Super Admin',status='active'",[$actor]);
$tag=bin2hex(random_bytes(5));$key=str_repeat('x',64);$emails=[];
$mail=function($to,$subject,$html)use(&$emails){if(!str_ends_with($to,'@example.invalid'))throw new RuntimeException('Only fake recipients');$emails[]=[$to,$subject,$html];return true;};
$m=new ManagedRecruitment($db,$key,$mail,'https://fixture.example.invalid');
$s=$m->createSchool(['school_name'=>'Audit Fixture '.$tag,'email'=>'school-'.$tag.'@example.invalid','school_type'=>'private','country'=>'Nigeria','state'=>'Edo','lga'=>'Benin City','address'=>'Synthetic road','authority_confirmed'=>true],$actor);
$job=['title'=>'Audit Fixture Vacancy','description'=>'Synthetic vacancy','role_type'=>'Mathematics','employment_type'=>'full-time','location'=>'Benin','application_deadline'=>gmdate('Y-m-d',time()+86400*30)];
AdminProcess::start($actor,'ManagedRecruitmentController@publish');
$pid=AdminProcess::id();
$batch=$m->publish(['school_id'=>$s['school_id'],'request_key'=>bin2hex(random_bytes(16)),'authority_confirmed'=>true,'jobs'=>[$job,$job]],$actor,true);
AdminProcess::finish(true,201,$batch);
check(one("SELECT batch_id FROM admin_processes WHERE process_id=?",[$pid])===$batch['batch_id'],'publish effect committed with process/batch correlation');
check((int)one("SELECT COUNT(*) FROM admin_process_events WHERE process_id=? AND event_type IN ('started','committed','completed')",[$pid])===3,'start, commit, completion events persisted');
AdminProcess::start($actor,'ManagedRecruitmentController@publish');
$sibling=$m->publish(['school_id'=>$s['school_id'],'request_key'=>bin2hex(random_bytes(16)),'authority_confirmed'=>true,'jobs'=>[$job]],$actor,true);
AdminProcess::finish(true,201,$sibling);
$teacher=one("SELECT user_id FROM initkey WHERE user_id<>? AND email LIKE '%@example.invalid' LIMIT 1",[$actor]);
if($teacher){execq("INSERT INTO applications(application_id,job_id,teacher_id,status) VALUES(?,?,?,'submitted')",['APP-'.$tag,$batch['job_ids'][0],$teacher]);}
$r=new AdminReversal($db,$key,$mail);
$impact=$r->impact($pid);
check($impact['eligible']&&count($impact['jobs'])===2,'lookup by process resolves exact batch');
$challenge=$r->challenge($batch['batch_id'],$actor);$last=end($emails);preg_match('/<strong>(\d{6})<\/strong>/',$last[2],$codes);$code=$codes[1];
check(str_ends_with($last[0],'@example.invalid')&&$last[0]===one('SELECT email FROM initkey WHERE user_id=?',[$actor]),'OTP addressed to verified fictional admin only');
check(one('SELECT code_hash FROM admin_reversal_challenges WHERE challenge_id=?',[$challenge['challenge_id']])!==$code,'OTP stored only hashed');
rejects(fn()=>$r->challenge($batch['batch_id'],$actor),'OTP resend throttled');
rejects(fn()=>$r->reverse($sibling['batch_id'],$actor,$challenge['challenge_id'],$code),'different batch cannot redeem OTP');
$wrong=$code==='111111'?'222222':'111111';
rejects(fn()=>$r->reverse($batch['batch_id'],$actor,$challenge['challenge_id'],$wrong),'incorrect OTP rejected');
check((int)one('SELECT attempts FROM admin_reversal_challenges WHERE challenge_id=?',[$challenge['challenge_id']])===1,'failed attempt persisted');
AdminProcess::start($actor,'AdminProcessController@reverse',$batch['batch_id']);
$rid=AdminProcess::id();
$out=$r->reverse($batch['batch_id'],$actor,$challenge['challenge_id'],$code);
AdminProcess::finish(true,200,$out);
check($out['reversed']&&one('SELECT status FROM job_batches WHERE batch_id=?',[$batch['batch_id']])==='closed','OTP confirmation closes batch');
check((int)one("SELECT COUNT(*) FROM jobs WHERE batch_id=? AND status='closed'",[$batch['batch_id']])===2,'all target open vacancies closed');
check(one('SELECT status FROM jobs WHERE job_id=?',[$sibling['job_ids'][0]])==='open','sibling vacancy remains open');
check(one('SELECT related_process_id FROM admin_processes WHERE process_id=?',[$rid])===$pid,'reversal links original process');
check((int)one('SELECT COUNT(*) FROM applications a JOIN jobs j ON j.job_id=a.job_id WHERE j.batch_id=?',[$batch['batch_id']])===($teacher?1:0),'applications retained');
rejects(fn()=>$r->reverse($batch['batch_id'],$actor,$challenge['challenge_id'],$code),'repeated reversal rejected');
check(one('SELECT status FROM school_guest_grants WHERE school_id=?',[$s['school_id']])==='active','school guest grant remains for sibling vacancies');
$obs=['id'=>'12345678-aaaa-bbbb-cccc-123456789012','event_id'=>'12345678-aaaa-bbbb-cccc-123456789013','action'=>'managed_batch_draft','state'=>'client_submitted','process_id'=>$rid];
AdminProcess::observe($db,$actor,[$obs,$obs]);
check((int)one("SELECT COUNT(*) FROM admin_process_events WHERE client_event_id=SHA2(CONCAT(?,':',?),256)",[$actor,$obs['event_id']])===1,'browser retry idempotent');
check(AdminProcess::listing($db,$batch['batch_id'],1)['total']>=3,'server search finds publication, reversal and browser observation');
execq("UPDATE admin_reversal_challenges SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE actor_id=?",[$actor]);
$first=$r->challenge($sibling['batch_id'],$actor);$last=end($emails);preg_match('/<strong>(\d{6})<\/strong>/',$last[2],$codes);$firstCode=$codes[1];
execq('UPDATE admin_reversal_challenges SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE challenge_id=?',[$first['challenge_id']]);
rejects(fn()=>$r->reverse($sibling['batch_id'],$actor,$first['challenge_id'],$firstCode),'expired OTP rejected');
execq("UPDATE admin_reversal_challenges SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE actor_id=?",[$actor]);
$second=$r->challenge($sibling['batch_id'],$actor);$last=end($emails);preg_match('/<strong>(\d{6})<\/strong>/',$last[2],$codes);$secondCode=$codes[1];
execq("UPDATE admin_reversal_challenges SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE actor_id=?",[$actor]);
$third=$r->challenge($sibling['batch_id'],$actor);
rejects(fn()=>$r->reverse($sibling['batch_id'],$actor,$second['challenge_id'],$secondCode),'resend invalidates previous still-active OTP');
execq("UPDATE internal_admin_profiles SET admin_role='Operations Admin' WHERE user_id=?",[$actor]);
rejects(fn()=>$r->challenge($sibling['batch_id'],$actor),'non-Super Admin cannot request OTP');
execq("UPDATE internal_admin_profiles SET admin_role='Super Admin' WHERE user_id=?",[$actor]);
execq("UPDATE admin_reversal_challenges SET created_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE actor_id=?",[$actor]);
$fail=new AdminReversal($db,$key,fn()=>false);
rejects(fn()=>$fail->challenge($sibling['batch_id'],$actor),'failed delivery does not issue usable OTP');
check((int)one("SELECT COUNT(*) FROM admin_reversal_challenges WHERE actor_id=? AND delivered=0 AND used_at IS NOT NULL",[$actor])>=1,'failed delivery challenge revoked');
AdminProcess::start($actor,'ManagedRecruitmentController@createSchool');
$failed=AdminProcess::id();AdminProcess::finish(false,422);
check(one("SELECT event_type FROM admin_process_events WHERE process_id=? ORDER BY event_id DESC LIMIT 1",[$failed])==='failed','known validation failure recorded');
AdminProcess::start($actor,'ManagedRecruitmentController@createSchool');
$unknown=AdminProcess::id();AdminProcess::finish(false,500);
check(one("SELECT event_type FROM admin_process_events WHERE process_id=? ORDER BY event_id DESC LIMIT 1",[$unknown])==='outcome_unknown','5xx outcome is unknown, not confirmed failure');
echo "Synthetic process reversal smoke passed.\n";
