<?php
require_once __DIR__.'/AdminProcess.php';
class AdminReversal {
    private $db; private $key; private $mail;
    public function __construct($db=null,$key=null,$mail=null){
        $this->db=$db?:DatabaseConnection::get();$this->db->exec("SET time_zone='+00:00'");
        $this->key=$key??(function_exists('env')?env('GUEST_ACCESS_SECRET',''):'');
        $this->mail=$mail?:fn($to,$subject,$body)=>MailHelper::send($to,$subject,$body);
    }
    private function q($s,$p=[]){$st=$this->db->prepare($s);$st->execute($p);return $st;}
    private function one($s,$p=[]){return $this->q($s,$p)->fetch(PDO::FETCH_ASSOC);}
    private function tx($fn){$this->db->beginTransaction();try{$v=$fn();$this->db->commit();return $v;}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}}
    private function actor($actor,$lock=false){
        $r=$this->one("SELECT u.email FROM internal_admin_profiles p JOIN initkey u ON u.user_id=p.user_id WHERE p.user_id=? AND p.status='active' AND p.admin_role='Super Admin' AND u.role='police' AND u.active=1 AND u.status='active' AND u.email_verified_at IS NOT NULL".($lock?' FOR UPDATE':''),[$actor]);
        if(!$r||!filter_var($r['email'],FILTER_VALIDATE_EMAIL))throw new DomainException('An active Super Admin with verified email is required');
        return $r;
    }
    private function secret(){if(!is_string($this->key)||strlen($this->key)<32)throw new RuntimeException('Reversal verification unavailable');return $this->key;}
    public function impact($id,$lock=false){
        if(!preg_match('/^(BAT|PRC)-[a-f0-9]{32}$/D',(string)$id))throw new DomainException('Enter a valid batch or process ID');
        $b=$this->one("SELECT b.batch_id,b.school_id,b.status,b.reversed_at,s.school_name FROM job_batches b JOIN schools s ON s.school_id=b.school_id WHERE b.batch_id=COALESCE((SELECT batch_id FROM admin_processes WHERE process_id=?),?)".($lock?' FOR UPDATE':''),[$id,$id]);
        if(!$b)throw new DomainException('Batch not found');
        $jobs=$this->q("SELECT job_id,title,status,publisher_type,application_type FROM jobs WHERE batch_id=? ORDER BY job_id".($lock?' FOR UPDATE':''),[$b['batch_id']])->fetchAll(PDO::FETCH_ASSOC);
        if(!$jobs||array_filter($jobs,fn($j)=>$j['publisher_type']!=='staffroom'||$j['application_type']!=='B'))throw new DomainException('Only managed Type B job batches can be reversed');
        $b['jobs']=$jobs;
        $b['applications']=(int)$this->q('SELECT COUNT(*) FROM applications a JOIN jobs j ON j.job_id=a.job_id WHERE j.batch_id=?',[$b['batch_id']])->fetchColumn();
        $b['eligible']=!$b['reversed_at']&&$b['status']==='published';
        return $b;
    }
    private function hashImpact($v){return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));}
    public function challenge($id,$actor){
        $key=$this->secret();
        $mail=$this->tx(function()use($id,$actor,$key){
            $a=$this->actor($actor,true);$impact=$this->impact($id,true);
            if(!$impact['eligible'])throw new DomainException('Batch is already reversed or not eligible');
            $r=$this->one("SELECT COUNT(*) count,COALESCE(SUM(created_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND),0) recent FROM admin_reversal_challenges WHERE actor_id=? AND created_at>UTC_TIMESTAMP()-INTERVAL 1 HOUR",[$actor]);
            if($r['count']>=5||$r['recent']>0)throw new DomainException('Wait before requesting another reversal code');
            $cid='REV-'.bin2hex(random_bytes(16));$code=(string)random_int(100000,999999);
            $this->q('UPDATE admin_reversal_challenges SET used_at=UTC_TIMESTAMP() WHERE actor_id=? AND used_at IS NULL',[$actor]);
            $this->q("INSERT INTO admin_reversal_challenges(challenge_id,actor_id,batch_id,impact_hash,code_hash,expires_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)",[$cid,$actor,$impact['batch_id'],$this->hashImpact($impact),hash_hmac('sha256',$cid.':'.$actor.':'.$impact['batch_id'].':'.$code,$key)]);
            return ['id'=>$cid,'batch'=>$impact['batch_id'],'email'=>$a['email'],'code'=>$code];
        });
        $ok=false;try{$ok=(bool)($this->mail)($mail['email'],'Staffroom batch reversal verification','<p>Confirm reversal of batch '.htmlspecialchars($mail['batch'],ENT_QUOTES,'UTF-8').'.</p><p>Your verification code: <strong>'.$mail['code'].'</strong>. It expires in five minutes. Do not share it.</p>');}catch(Throwable $e){}
        $this->q("UPDATE admin_reversal_challenges SET delivered=?,used_at=IF(?=1,used_at,UTC_TIMESTAMP()) WHERE challenge_id=?",[$ok?1:0,$ok?1:0,$mail['id']]);
        if(!$ok)throw new DomainException('Code delivery failed. No batch changes were made.');
        return ['challenge_id'=>$mail['id'],'batch_id'=>$mail['batch'],'expires_in'=>300];
    }
    public function reverse($id,$actor,$challenge,$code){
        $key=$this->secret();
        if(!is_string($code)||!preg_match('/^\d{6}$/D',$code)||!is_string($challenge)||!preg_match('/^REV-[a-f0-9]{32}$/D',$challenge))throw new DomainException('Invalid verification code');
        $r=$this->tx(function()use($id,$actor,$challenge,$code,$key){
            $this->actor($actor,true);$impact=$this->impact($id,true);
            if(!$impact['eligible'])return ['error'=>'Batch is already reversed or not eligible'];
            $c=$this->one("SELECT * FROM admin_reversal_challenges WHERE challenge_id=? AND actor_id=? AND batch_id=? AND delivered=1 AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() AND attempts<5 FOR UPDATE",[$challenge,$actor,$impact['batch_id']]);
            if(!$c)return ['error'=>'Invalid or expired verification code'];
            $this->q('UPDATE admin_reversal_challenges SET attempts=attempts+1 WHERE challenge_id=?',[$challenge]);
            if(!hash_equals($c['code_hash'],hash_hmac('sha256',$challenge.':'.$actor.':'.$impact['batch_id'].':'.$code,$key)))return ['error'=>'Invalid or expired verification code'];
            $this->q('UPDATE admin_reversal_challenges SET used_at=UTC_TIMESTAMP() WHERE challenge_id=?',[$challenge]);
            if(!hash_equals($c['impact_hash'],$this->hashImpact($impact)))return ['error'=>'Batch changed; review the updated impact and request a new code'];
            $batch=$impact['batch_id'];
            $original=$this->q("SELECT process_id FROM admin_processes WHERE batch_id=? AND action='ManagedRecruitmentController@publish' ORDER BY started_at LIMIT 1",[$batch])->fetchColumn()?:null;
            $this->q("UPDATE job_batches SET status='closed',reversed_at=UTC_TIMESTAMP(),reversed_by=?,reversal_process_id=? WHERE batch_id=?",[$actor,AdminProcess::id(),$batch]);
            $this->q("UPDATE jobs SET status='closed' WHERE batch_id=? AND status IN ('open','published')",[$batch]);
            AdminProcess::effect($this->db,$batch,$original,true);
            return ['batch_id'=>$batch,'reversed'=>true,'preserved_applications'=>$impact['applications']];
        });
        if(isset($r['error']))throw new DomainException($r['error']);
        AdminProcess::committed();return $r;
    }
}
