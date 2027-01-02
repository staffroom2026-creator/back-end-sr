<?php
// This smoke test intentionally uses only a synthetic local schema with a
// strict name prefix. It never loads API configuration, mail, or hosted DB.
$schema=$argv[1] ?? '';
if (!preg_match('/^sr_identity_fixture_[0-9]{10}$/D',$schema)) throw new RuntimeException('Synthetic fixture DB only');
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
foreach (['User','SchoolMembership','SchoolProfile','Job','Notification'] as $model) require_once __DIR__.'/../app/models/'.$model.'.php';
function check($condition,$message){if(!$condition)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
$users=new User();$members=new SchoolMembership();$schools=new SchoolProfile();$jobs=new Job();$notifications=new Notification();
$owner=$users->findById('test-owner');
check($owner->role==='school' && $owner->school_id==='test-owner','legacy school admin resolves to independent institution without losing history');
check($schools->getByUserId('test-owner')->school_name==='Synthetic School','school profile is resolved via membership');
check($jobs->isOwner('test-job','test-owner','test-owner'),'existing job kept its institutional ownership');
check($users->updateAccount('test-owner',['full_name'=>'Changed Person','phone'=>'999']),'personal profile update succeeds');
check($users->findById('test-owner')->full_name==='Changed Person','personal profile read uses user_profiles');
check($schools->getById('test-owner')->school_name==='Synthetic School' && $schools->getById('test-owner')->phone==='100','personal update does not change school contact');
check($schools->createOrUpdate('test-owner',['email'=>'school@example.invalid','phone'=>'555','school_name'=>'Updated Synthetic School']),'school profile update succeeds');
check($users->findById('test-owner')->email==='owner@example.invalid' && $users->findById('test-owner')->phone==='999','school update does not change login or personal contact');
check($notifications->create(null,'Test school notice','Synthetic','general',null,null,'test-owner'),'institutional notice can exist independently of a user');
check($members->revoke('test-owner','test-owner','test-operator'),'internal-admin membership revocation succeeds');
check($users->findById('test-owner')->role==='user' && !$schools->getByUserId('test-owner'),'revoked user still exists but has no school role, even on fresh token resolution');
check($schools->getById('test-owner')->school_name==='Updated Synthetic School','school remains after access removal');
check(!$schools->createOrUpdate('test-owner',['school_name'=>'Unauthorized']),'revoked account cannot update the school');
check($notifications->getByUser('test-owner')['pagination']['total']===0,'revoked user cannot retrieve institutional notification from personal scope');
check($members->assign('test-owner','replacement@example.invalid','test-operator'),'platform administrator assigns verified existing user');
$replacement=$users->findById('test-replacement');
check($replacement->role==='school' && in_array('teacher',$replacement->roles,true) && $replacement->school_id==='test-owner','replacement has school workspace while retaining teacher role');
check($schools->getByUserId('test-replacement')->school_name==='Updated Synthetic School','replacement sees same school data');
check($jobs->isOwner('test-job',$replacement->school_id,$replacement->user_id),'replacement owns existing job through school membership');
check(!$jobs->isOwner('test-job','different-school','test-owner'),'historical creator user ID cannot bypass institutional ownership');
check($notifications->getByUser('test-replacement',1,10,'test-owner')['pagination']['total']===1,'replacement can retrieve preserved institutional notifications');
check(!$members->assign('test-owner','owner@example.invalid','test-operator'),'cannot silently replace active administrator');
$new=$users->register_sch(['role'=>'school','full_name'=>'New Synthetic School','terms'=>'yes','email'=>'fresh-school@example.invalid','phone'=>'888','password'=>'Synthetic-password-42']);
check(is_array($new)&&!empty($new['user_id']),'existing school registration creates user and institution atomically');
$newUser=$users->findById($new['user_id']);
check($newUser->school_id!==$newUser->user_id && $newUser->role==='school','new school has independent ID and creator automatically receives school access');
check($schools->getByUserId($newUser->user_id)->school_name==='New Synthetic School','original school onboarding data remains institution data');
echo 'School identity smoke test passed.'.PHP_EOL;
