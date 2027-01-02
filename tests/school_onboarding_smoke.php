<?php
// Local synthetic fixture only. No production configuration, emails or exports.
$schema=$argv[1]??'';
if(!preg_match('/^sr_onboarding_fixture_[0-9]{4,14}$/D',$schema))throw new RuntimeException('Synthetic fixture DB only');
class Database {
    private $pdo;
    private $stmt;
    public function __construct(){
        global $schema;
        $this->pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$schema.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    }
    public function query($sql){$this->stmt=$this->pdo->prepare($sql);}
    public function bind($p,$v,$type=null){$this->stmt->bindValue($p,$v,$type ?? ($v===null?PDO::PARAM_NULL:(is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR)));}
    public function execute(){return $this->stmt->execute();}
    public function single(){$this->execute();return $this->stmt->fetch(PDO::FETCH_OBJ);}
    public function resultSet(){$this->execute();return $this->stmt->fetchAll(PDO::FETCH_OBJ);}
    public function rowCount(){return $this->stmt->rowCount();}
    public function beginTransaction(){return $this->pdo->beginTransaction();}
    public function commit(){return $this->pdo->commit();}
    public function rollBack(){if($this->pdo->inTransaction())return $this->pdo->rollBack();return false;}
}

require_once __DIR__.'/../app/models/User.php';
require_once __DIR__.'/../app/models/SchoolOnboarding.php';
require_once __DIR__.'/../app/models/SchoolMembership.php';
require_once __DIR__.'/../app/models/ManagedRecruitment.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException('FAIL: '.$msg);echo "PASS: $msg\n";}
function rejected($fn,$status,$msg){try{$fn();}catch(DomainException $e){check($e->getCode()===$status,$msg);return;}throw new RuntimeException('FAIL: '.$msg);}
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$schema.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$users=new User();$members=new SchoolMembership();$service=new SchoolOnboarding($pdo);
$tag=bin2hex(random_bytes(5));
$register=function($label,$email=null)use($users,$tag){
    $r=$users->register_sch(['role'=>'school','school_onboarding'=>'search_first','first_name'=>$label,'last_name'=>'Representative','full_name'=>$label.' Representative','email'=>$email??$label.'-'.$tag.'@example.invalid','phone'=>'123456789','terms'=>'yes','password'=>'Synthetic!Password9']);
    check(is_array($r)&&!empty($r['user_id']),'register '.$label);
    return $r['user_id'];
};
$first=$register('New');$u=$users->findById($first);
check($u->role==='user'&&!$u->school_id&&$u->first_name==='New'&&$u->last_name==='Representative','unverified person has names but no school, no school role');
rejected(fn()=>$service->search($first,'Fixture'),403,'unverified person cannot search');
$users->verifyUserEmail($first);
check($users->findById($first)->school_onboarding['state']==='search','verified search intent survives fresh account lookup');
$payload=['school_name'=>'Fixture Academy '.$tag,'school_type'=>'private','country'=>'Nigeria','state'=>'Edo','lga'=>'Benin City','address'=>'Synthetic road','email'=>'school-'.$tag.'@example.invalid','phone'=>'123456789','administrator_role'=>'Principal'];
$created=$service->create($first,$payload);$school=$created['school_profile']['school_id'];
check($school!==$first && $users->findById($first)->role==='school','institution and first verified membership committed separately from user');
check($service->create($first,$payload)['school_profile']['school_id']===$school,'lost-response retry returns same school');
check($pdo->query("SELECT administrator_position FROM school_memberships WHERE school_id=".$pdo->quote($school))->fetchColumn()==='Principal','workplace position separate from membership role');
$actor=$register('Operator');$users->verifyUserEmail($actor);$pdo->prepare("UPDATE initkey SET role='police' WHERE user_id=?")->execute([$actor]);
$managed=new ManagedRecruitment($pdo,str_repeat('x',64),fn()=>true,'https://fixture.example.invalid');
$existing=$managed->createSchool(['school_name'=>'Managed Academy '.$tag,'email'=>'managed-'.$tag.'@example.invalid','school_type'=>'private','country'=>'Nigeria','state'=>'Edo','lga'=>'Benin City','address'=>'Synthetic road','authority_confirmed'=>true],$actor);
$target=$existing['school_id'];
$claimant=$register('Claimant','managed-'.$tag.'@example.invalid');$users->verifyUserEmail($claimant);
check($users->findById($claimant)->role==='user' && $users->findById($claimant)->school_onboarding['state']==='search','matching contact email does not automatically create claim or grant access');
$rows=$service->search($claimant,'Academy '.$tag)['schools'];
check(count($rows)===2 && count(array_filter($rows,fn($r)=>$r['claimed']))===1&&!isset($rows[0]['email'],$rows[0]['user_id']),'directory exposes minimal school records and correct claim state');
rejected(fn()=>$service->claim($claimant,$school,['administrator_role'=>'Principal']),409,'already claimed school cannot be taken over');
rejected(fn()=>$service->create($claimant,$payload),409,'duplicate institution rejected before creation');
$c=$service->claim($claimant,$target,['administrator_role'=>'Head Teacher']);
check($c['claim_status']==='pending' && $users->findById($claimant)->role==='user','claim pending does not grant access');
check($service->claim($claimant,$target,['administrator_role'=>'Head Teacher'])['claim_id']===$c['claim_id'],'claim retry preserves receipt');
$pending=$users->findById($claimant)->school_onboarding;
check($pending['state']==='pending'&&$pending['claim_id']===$c['claim_id'],'pending receipt survives reload and new sign-in');
rejected(fn()=>$service->create($claimant,array_merge($payload,['school_name'=>'Different '.$tag,'email'=>'new-'.$tag.'@example.invalid'])),422,'pending claimant cannot create a second institution');
check($members->assign($target,'managed-'.$tag.'@example.invalid',$actor),'platform admin grants verified claim');
$u=$users->findById($claimant);
check($u->role==='school'&&$u->school_id===$target&&$u->school_onboarding===null,'approved claimant receives the same institution, no new school');
check($pdo->query("SELECT administrator_position FROM school_memberships WHERE school_id=".$pdo->quote($target))->fetchColumn()==='Head Teacher','claim position carried into membership');
check($members->revoke($target,$claimant,$actor),'platform admin revokes school access');
$u=$users->findById($claimant);check($u->role==='user'&&$u->school_onboarding===null&&!$u->school_id,'former administrator routes to ordinary personal account');
rejected(fn()=>$service->search($claimant,'Academy'),403,'revoked account cannot search as active setup');
rejected(fn()=>$service->create($claimant,$payload),403,'revoked account cannot reuse completed setup');
echo "Search-first onboarding synthetic checks passed.\n";
