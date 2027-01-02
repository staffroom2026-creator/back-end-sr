<?php
// Institutional recruitment service. All identifiers and tenant scope are server-derived.
class ManagedRecruitment {
    private $db;
    private $key;
    private $mailer;
    private $frontend;
    public function __construct($db = null, $key = null, $mailer = null, $frontend = null) {
        $this->db = $db ?: DatabaseConnection::get(); $this->db->exec("SET time_zone='+00:00'");
        $this->key = $key ?? (function_exists('env') ? env('GUEST_ACCESS_SECRET','') : '');
        $this->mailer = $mailer ?: function($to,$subject,$html){ return MailHelper::send($to,$subject,$html); };
        $this->frontend = rtrim($frontend ?? (function_exists('env') ? env('GUEST_FRONTEND_ORIGIN','') : ''),'/');
    }
    private function id($prefix){return $prefix.'-'.bin2hex(random_bytes(16));}
    private function q($sql,$params=[]){$st=$this->db->prepare($sql);$st->execute($params);return $st;}
    private function one($sql,$params=[]){return $this->q($sql,$params)->fetch(PDO::FETCH_OBJ);}
    private function all($sql,$params=[]){return $this->q($sql,$params)->fetchAll(PDO::FETCH_OBJ);}
    private function tx($fn){$this->db->beginTransaction();try{$r=$fn();$this->db->commit();return $r;}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}}
    private function text($value,$name,$max=255,$required=true){
        if(!is_string($value) || mb_strlen(trim($value))>$max || ($required && trim($value)===''))throw new DomainException('Invalid '.$name);
        return trim($value);
    }
    private function secret(){if(!is_string($this->key)||strlen($this->key)<32)throw new RuntimeException('Guest access is not configured');return $this->key;}
    private function frontend(){if(!preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D',$this->frontend))throw new RuntimeException('Guest email origin is not configured');return $this->frontend;}
    private function html($x){return htmlspecialchars((string)$x,ENT_QUOTES,'UTF-8');}
    private function token($token){if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Access link unavailable');return hash('sha256',$token);}
    private function browser($value){if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))throw new DomainException('Browser verification required');return hash('sha256',$value);}
    public function schools($search,$page=1){
        $s='%'.trim((string)$search).'%';$offset=(max(1,(int)$page)-1)*20;
        $total=$this->one("SELECT COUNT(*) total FROM schools WHERE school_name LIKE ? OR state LIKE ? OR lga LIKE ?",[$s,$s,$s])->total;
        $rows=$this->all("SELECT s.school_id,s.school_name,s.school_type,s.email,s.state,s.lga,s.admin_status,EXISTS(SELECT 1 FROM school_memberships m WHERE m.school_id=s.school_id AND m.status='active') registered FROM schools s WHERE s.school_name LIKE ? OR s.state LIKE ? OR s.lga LIKE ? ORDER BY s.school_name,s.school_id LIMIT 20 OFFSET ".(int)$offset,[$s,$s,$s]);
        return ['schools'=>$rows,'total'=>(int)$total];
    }
    public function claims($schoolId){
        return $this->all("SELECT c.claim_id,c.user_id,c.submitted_name,c.administrator_position,c.created_at,u.email,p.full_name FROM school_claim_requests c JOIN initkey u ON u.user_id=c.user_id LEFT JOIN user_profiles p ON p.user_id=c.user_id WHERE c.school_id=? AND c.status='pending' AND u.active=1 AND u.status='active' AND u.email_verified_at IS NOT NULL ORDER BY c.created_at",[$schoolId]);
    }
    public function createSchool($data,$actor){
        $name=$this->text($data['school_name']??'','school name');
        $email=strtolower($this->text($data['email']??'','designated email'));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||empty($data['authority_confirmed']))throw new DomainException('Confirm the designated school contact and authority');
        $state=$this->text($data['state']??'','state',100);$lga=$this->text($data['lga']??'','city/LGA',100);
        $country=$this->text($data['country']??'Nigeria','country',100);$type=$this->text($data['school_type']??'','school type',100);
        $address=$this->text($data['address']??'','address',2000);
        $phone=$this->text($data['phone']??'','phone',50,false);$website=$this->text($data['website']??'','website',255,false);
        if($website!==''&&!preg_match('~^https?://~i',$website))throw new DomainException('Website must be an http or https URL');
        // Exact institutional match must be reviewed, not duplicated.
        $match=$this->one('SELECT school_id FROM schools WHERE LOWER(TRIM(school_name))=LOWER(?) AND LOWER(TRIM(state))=LOWER(?) AND LOWER(TRIM(lga))=LOWER(?) LIMIT 1',[$name,$state,$lga]);
        if($match)throw new DomainException('A matching school exists; select it from the directory');
        $id=$this->id('SCH');$profile=$this->id('SP');
        $this->q("INSERT INTO schools(school_id,profile_id,school_name,school_type,email,phone,country,state,lga,address,website,verification_status,is_verified,setup_completed) VALUES(?,?,?,?,?,?,?,?,?,?,?,'unverified',0,1)",[$id,$profile,$name,$type,$email,$phone,$country,$state,$lga,$address,$website]);
        return ['school_id'=>$id,'school_name'=>$name,'email'=>$email,'state'=>$state,'lga'=>$lga,'registered'=>0,'admin_status'=>'active'];
    }
    private function school($id,$lock=false){
        $s=$this->one("SELECT s.*, EXISTS(SELECT 1 FROM school_memberships m WHERE m.school_id=s.school_id AND m.status='active') registered FROM schools s WHERE s.school_id=?".($lock?' FOR UPDATE':''),[$id]);
        if(!$s||$s->admin_status!=='active')throw new DomainException('School unavailable');
        return $s;
    }
    private function validateJob($j){
        if(!is_array($j))throw new DomainException('Invalid vacancy');
        $result=[];
        foreach(['title'=>255,'description'=>10000,'role_type'=>100,'employment_type'=>100,'location'=>255,'teaching_level'=>100,'required_experience'=>100,'salary_range'=>100,'required_qualification'=>255,'requirements'=>10000,'responsibilities'=>10000] as $k=>$max){
            $result[$k]=$this->text($j[$k]??'',$k,$max,in_array($k,['title','description','role_type','employment_type','location'],true));
        }
        $deadline=$j['application_deadline']??null;
        if(!$deadline||!is_string($deadline)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$deadline)||!checkdate((int)substr($deadline,5,2),(int)substr($deadline,8,2),(int)substr($deadline,0,4))||$deadline<gmdate('Y-m-d'))throw new DomainException('A valid future application deadline is required');
        $result['application_deadline']=$deadline;return $result;
    }
    public function publish($data,$actor,$canGuest){
        $schoolId=$this->text($data['school_id']??'','school',300);
        $key=$this->text($data['request_key']??'','request key',128);
        if(strlen($key)<16)throw new DomainException('Invalid request key');
        $jobs=$data['jobs']??null;if(!is_array($jobs)||count($jobs)<1||count($jobs)>20)throw new DomainException('Add between one and twenty vacancies');
        $jobs=array_map([$this,'validateJob'],$jobs);$key=hash('sha256',$key);
        $result=$this->tx(function()use($schoolId,$key,$jobs,$actor,$canGuest,$data){
            $s=$this->school($schoolId,true);
            $old=$this->one('SELECT batch_id,school_id FROM job_batches WHERE created_by_user_id=? AND request_key=?',[$actor,$key]);
            if($old){if($old->school_id!==$schoolId)throw new DomainException('Request key already used');return ['batch_id'=>$old->batch_id,'job_ids'=>array_column($this->all('SELECT job_id FROM jobs WHERE batch_id=?',[$old->batch_id]),'job_id'),'registered'=>(bool)$s->registered,'duplicate'=>true];}
            if(!$s->registered){
                if(!$canGuest||empty($data['authority_confirmed'])||!filter_var($s->email,FILTER_VALIDATE_EMAIL))throw new DomainException('Authorized guest access and confirmed school email required');
                $this->secret();$this->frontend();
            }
            $id=$this->id('BAT');$this->q('INSERT INTO job_batches(batch_id,school_id,created_by_user_id,request_key) VALUES(?,?,?,?)',[$id,$schoolId,$actor,$key]);$ids=[];
            foreach($jobs as $j){
                $jid=$this->id('JOB');$ids[]=$jid;
                $this->q("INSERT INTO jobs(job_id,school_id,created_by_user_id,batch_id,publisher_type,application_type,title,description,role_type,employment_type,location,teaching_level,required_experience,salary_range,required_qualification,requirements,responsibilities,application_deadline,status) VALUES(?,?,?,?,'staffroom','B',?,?,?,?,?,?,?,?,?,?,?,?,'open')",array_merge([$jid,$schoolId,$actor,$id],array_values($j)));
            }
            if(class_exists('AdminProcess',false))AdminProcess::effect($this->db,$id);
            return ['batch_id'=>$id,'job_ids'=>$ids,'registered'=>(bool)$s->registered,'duplicate'=>false];
        });
        if(class_exists('AdminProcess',false))AdminProcess::committed();
        // Publication is atomic; SMTP delivery is a separately reported result.
        $result['delivery']=$result['registered']?'registered_school':'not_sent';
        if(!$result['registered']&&!$result['duplicate']){
            try{$result['delivery']=$this->issue($schoolId,$actor,$result['batch_id'],false);}catch(Throwable $e){$result['delivery']='failed';}
        }elseif(!$result['registered']){
            $row=$this->one("SELECT status FROM guest_email_deliveries WHERE batch_id=? AND kind='publication' ORDER BY created_at DESC LIMIT 1",[$result['batch_id']]);
            $result['delivery']=$row?$row->status:'not_sent';
        }
        return $result;
    }
    private function eligible($grantId,$lock=false){
        $g=$this->one("SELECT g.*,s.school_name,s.email AS current_email,s.admin_status,EXISTS(SELECT 1 FROM school_memberships m WHERE m.school_id=s.school_id AND m.status='active') registered FROM school_guest_grants g JOIN schools s ON s.school_id=g.school_id WHERE g.grant_id=?".($lock?' FOR UPDATE':''),[$grantId]);
        if(!$g||$g->status!=='active'||$g->admin_status!=='active'||$g->registered||strcasecmp($g->current_email??'',$g->contact_email)!==0)throw new DomainException('School guest access unavailable');
        return $g;
    }
    public function issue($schoolId,$actor,$batchId=null,$reactivate=false){
        $this->secret();$this->frontend();
        $mail=$this->tx(function()use($schoolId,$actor,$batchId,$reactivate){
            $s=$this->school($schoolId,true);
            if($s->registered||!filter_var($s->email,FILTER_VALIDATE_EMAIL))throw new DomainException('School guest access unavailable');
            if(!$this->one("SELECT job_id FROM jobs WHERE school_id=? AND application_type='B' AND status IN ('open','published','closed') LIMIT 1",[$schoolId]))throw new DomainException('No eligible vacancies');
            $g=$this->one('SELECT * FROM school_guest_grants WHERE school_id=? FOR UPDATE',[$schoolId]);
            if(!$g){$id=$this->id('GR');$this->q('INSERT INTO school_guest_grants(grant_id,school_id,contact_email,issued_by) VALUES(?,?,?,?)',[$id,$schoolId,strtolower($s->email),$actor]);}
            else{
                $id=$g->grant_id;
                if($g->status!=='active'||strcasecmp($g->contact_email,$s->email)!==0){
                    if(!$reactivate)throw new DomainException('Guest grant needs explicit reauthorization');
                    $this->q("UPDATE guest_sessions SET revoked_at=UTC_TIMESTAMP() WHERE grant_id=? AND revoked_at IS NULL",[$id]);
                    $this->q("UPDATE guest_access_links SET revoked_at=UTC_TIMESTAMP() WHERE grant_id=? AND revoked_at IS NULL",[$id]);
                    $this->q("UPDATE school_guest_grants SET status='active',contact_email=?,issued_by=?,revoked_at=NULL WHERE grant_id=?",[strtolower($s->email),$actor,$id]);
                }
            }
            $g=$this->eligible($id,true);
            if($batchId){$batch=$this->one('SELECT batch_id FROM job_batches WHERE batch_id=? AND school_id=? AND reversed_at IS NULL',[$batchId,$schoolId]);if(!$batch)throw new DomainException('Batch unavailable');}
            return $this->newLink($g,$batchId,$batchId?'publication':'new_link');
        });return $this->deliverLink($mail);
    }
    private function newLink($g,$batchId,$kind){
        $rate=$this->one("SELECT COUNT(*) total,COALESCE(SUM(created_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND),0) recent FROM guest_email_deliveries WHERE grant_id=? AND kind IN ('publication','new_link') AND created_at>UTC_TIMESTAMP()-INTERVAL 1 DAY",[$g->grant_id]);
        if($rate->total>=12||($kind!=='publication'&&$rate->recent>0))throw new DomainException('Please wait before requesting another link');
        if($batchId&&$this->one("SELECT delivery_id FROM guest_email_deliveries WHERE batch_id=? AND status IN ('sent','pending') LIMIT 1",[$batchId]))throw new DomainException('Publication email already sent or pending');
        // Each publication has its own link; never revive a consumed link.
        $token=bin2hex(random_bytes(32));$id=$this->id('LNK');$delivery=$this->id('EML');
        $this->q("INSERT INTO guest_access_links(link_id,grant_id,token_hash,expires_at) VALUES(?,?,?,UTC_TIMESTAMP()+INTERVAL 24 HOUR)",[$id,$g->grant_id,hash('sha256',$token)]);
        $this->q('INSERT INTO guest_email_deliveries(delivery_id,grant_id,link_id,batch_id,kind) VALUES(?,?,?,?,?)',[$delivery,$g->grant_id,$id,$batchId,$kind]);
        return ['id'=>$delivery,'link_id'=>$id,'email'=>$g->contact_email,'school'=>$g->school_name,'url'=>$this->frontend().'/school-access#'.$token];
    }
    private function send($mail,$subject,$body){
        $ok=false;try{$ok=(bool)($this->mailer)($mail['email'],$subject,$body);}catch(Throwable $e){}
        $this->q("UPDATE guest_email_deliveries SET status=?,sent_at=IF(?=1,UTC_TIMESTAMP(),NULL) WHERE delivery_id=?",[$ok?'sent':'failed',$ok?1:0,$mail['id']]);
        if(!$ok&&isset($mail['link_id']))$this->q("UPDATE guest_access_links SET revoked_at=UTC_TIMESTAMP() WHERE link_id=? AND used_at IS NULL",[$mail['link_id']]);
        return $ok?'sent':'failed';
    }
    private function deliverLink($mail){return $this->send($mail,'Staffroom school recruitment access','<p>Recruitment access for '.$this->html($mail['school']).'.</p><p><a href="'.$this->html($mail['url']).'">View your vacancies securely</a></p><p>The link expires in 24 hours. You will receive a separate verification code. If unexpected, ignore this message or contact Staffroom.</p>');}
    public function reissue($raw){
        $this->secret();$hash=$this->token($raw);
        $mail=$this->tx(function()use($hash){
            $l=$this->one('SELECT * FROM guest_access_links WHERE token_hash=?',[$hash]);
            if(!$l||$l->revoked_at||(!$l->used_at&&strtotime($l->expires_at.' UTC')>time()))throw new DomainException('Request unavailable');
            $g=$this->eligible($l->grant_id,true);
            // Do not renew older links indefinitely; authorized staff can issue another.
            if(strtotime($l->created_at.' UTC')<time()-30*86400)throw new DomainException('Request unavailable');
            return $this->newLink($g,null,'new_link');
        });return $this->deliverLink($mail);
    }
    public function startOtp($raw,$browser){
        $key=$this->secret();$hash=$this->token($raw);$browserHash=$this->browser($browser);
        $mail=$this->tx(function()use($hash,$browserHash,$key){
            $l=$this->one('SELECT * FROM guest_access_links WHERE token_hash=?',[$hash]);if(!$l)throw new DomainException('Access link unavailable');
            $g=$this->eligible($l->grant_id,true);
            $l=$this->one("SELECT * FROM guest_access_links WHERE link_id=? AND used_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE",[$l->link_id]);if(!$l)throw new DomainException('Access link expired or already used');
            $rate=$this->one("SELECT COUNT(*) total,COALESCE(SUM(created_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND),0) recent FROM guest_email_deliveries WHERE grant_id=? AND kind='otp' AND created_at>UTC_TIMESTAMP()-INTERVAL 1 HOUR",[$g->grant_id]);
            if($rate->total>=5||$rate->recent>0)throw new DomainException('Wait before requesting another code');
            $code=(string)random_int(100000,999999);$id=$this->id('OTP');$delivery=$this->id('EML');
            $this->q("UPDATE guest_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE link_id=? AND used_at IS NULL",[$l->link_id]);
            $this->q("INSERT INTO guest_otp_challenges(challenge_id,link_id,browser_hash,code_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)",[$id,$l->link_id,$browserHash,hash_hmac('sha256',$id.':'.$code,$key)]);
            $this->q("INSERT INTO guest_email_deliveries(delivery_id,grant_id,link_id,kind) VALUES(?,?,?,'otp')",[$delivery,$g->grant_id,$l->link_id]);
            return ['id'=>$delivery,'challenge_id'=>$id,'email'=>$g->contact_email,'code'=>$code];
        });
        $status=$this->send($mail,'Staffroom school access code','<p>Your Staffroom code is <strong>'.$this->html($mail['code']).'</strong>. It expires in five minutes. Do not share it. If unexpected, ignore this email.</p>');
        if($status!=='sent'){$this->q("UPDATE guest_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE challenge_id=?",[$mail['challenge_id']]);throw new DomainException('Code delivery failed. Please try again later.');}
        return ['challenge_id'=>$mail['challenge_id'],'expires_in'=>300];
    }
    public function verify($raw,$challenge,$code,$browser){
        $key=$this->secret();$hash=$this->token($raw);$bh=$this->browser($browser);
        if(!is_string($code)||!preg_match('/^\d{6}$/D',$code))throw new DomainException('Invalid verification code');
        $out=$this->tx(function()use($key,$hash,$challenge,$code,$bh){
            $l=$this->one('SELECT * FROM guest_access_links WHERE token_hash=?',[$hash]);if(!$l)throw new DomainException('Access link unavailable');
            $g=$this->eligible($l->grant_id,true);
            $l=$this->one("SELECT * FROM guest_access_links WHERE link_id=? AND used_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE",[$l->link_id]);if(!$l)throw new DomainException('Access link expired or already used');
            $c=$this->one("SELECT * FROM guest_otp_challenges WHERE challenge_id=? AND link_id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() AND attempts<5 FOR UPDATE",[$challenge,$l->link_id]);
            if(!$c||!hash_equals($c->browser_hash,$bh))return false;
            $this->q('UPDATE guest_otp_challenges SET attempts=attempts+1 WHERE challenge_id=?',[$challenge]);
            if(!hash_equals($c->code_hash,hash_hmac('sha256',$challenge.':'.$code,$key)))return false;
            $sid=$this->id('GST');$expires=time()+600;
            $this->q('UPDATE guest_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE challenge_id=?',[$challenge]);
            $this->q('UPDATE guest_access_links SET used_at=UTC_TIMESTAMP() WHERE link_id=?',[$l->link_id]);
            $this->q("INSERT INTO guest_sessions(session_id,grant_id,browser_hash,link_id,expires_at) VALUES(?,?,?,?,FROM_UNIXTIME(?))",[$sid,$g->grant_id,$bh,$l->link_id,$expires]);
            return ['sid'=>$sid,'grant'=>$g->grant_id,'school'=>$g->school_id,'expires_at'=>$expires];
        });
        if(!$out)throw new DomainException('Invalid or expired verification code');
        $out['jwt']=JWT::encode(['purpose'=>'school_guest','aud'=>'staffroom-guest','sid'=>$out['sid'],'grant'=>$out['grant'],'school'=>$out['school'],'exp'=>$out['expires_at']],$key,'HS256');
        return $out;
    }
    public function session($jwt,$browser){
        $key=$this->secret();$bh=$this->browser($browser);
        if(!is_string($jwt)||strlen($jwt)>2048)throw new DomainException('Session expired');
        try{$t=JWT::decode($jwt,$key,true);}catch(Throwable $e){throw new DomainException('Session expired');}
        if(!$t||($t->purpose??'')!=='school_guest'||($t->aud??'')!=='staffroom-guest'||!isset($t->sid,$t->grant,$t->school,$t->exp)||$t->exp<=time())throw new DomainException('Session expired');
        $g=$this->eligible($t->grant);
        $s=$this->one("SELECT * FROM guest_sessions WHERE session_id=? AND grant_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()",[$t->sid,$g->grant_id]);
        if(!$s||$g->school_id!==$t->school||!hash_equals($s->browser_hash,$bh))throw new DomainException('Session expired');
        return ['sid'=>$s->session_id,'school_id'=>$g->school_id,'school_name'=>$g->school_name,'expires_at'=>(int)$t->exp];
    }
    public function vacancies($session,$page=1){
        $offset=(max(1,(int)$page)-1)*20;$school=$session['school_id'];
        $rows=$this->all("SELECT j.job_id,j.batch_id,j.title,j.role_type,j.location,j.description,j.status,j.application_deadline,(SELECT COUNT(*) FROM applications a JOIN initkey u ON u.user_id=a.teacher_id WHERE a.job_id=j.job_id AND a.status<>'withdrawn' AND u.status<>'deleted') applicant_count FROM jobs j WHERE j.school_id=? AND j.application_type='B' AND j.status IN ('open','published','closed') ORDER BY j.created_at DESC,j.job_id LIMIT 20 OFFSET ".(int)$offset,[$school]);
        $total=$this->one("SELECT COUNT(*) total FROM jobs WHERE school_id=? AND application_type='B' AND status IN ('open','published','closed')",[$school])->total;
        return ['jobs'=>$rows,'total'=>(int)$total,'school_name'=>$session['school_name'],'expires_at'=>$session['expires_at']];
    }
    public function applicants($session,$jobId,$page=1){
        $school=$session['school_id'];$job=$this->one("SELECT job_id,title FROM jobs WHERE school_id=? AND job_id=? AND application_type='B' AND status IN ('open','published','closed')",[$school,$jobId]);
        if(!$job)throw new DomainException('Vacancy unavailable');
        $offset=(max(1,(int)$page)-1)*20;
        $rows=$this->all("SELECT a.application_id,a.status,a.created_at applied_at,p.full_name teacher_name,u.email teacher_email,p.phone teacher_phone,t.role_title,t.qualification,t.experience_years,t.location,t.bio,a.cover_letter,CASE WHEN a.cv_url IS NOT NULL AND a.cv_url<>'' THEN 1 ELSE 0 END has_cv FROM applications a JOIN jobs j ON j.job_id=a.job_id JOIN initkey u ON u.user_id=a.teacher_id LEFT JOIN user_profiles p ON p.user_id=u.user_id LEFT JOIN teacher_profiles t ON t.user_id=u.user_id WHERE j.school_id=? AND j.job_id=? AND j.application_type='B' AND j.status IN ('open','published','closed') AND a.status<>'withdrawn' AND u.status<>'deleted' ORDER BY a.created_at DESC,a.application_id LIMIT 20 OFFSET ".(int)$offset,[$school,$jobId]);
        $total=$this->one("SELECT COUNT(*) total FROM applications a JOIN initkey u ON u.user_id=a.teacher_id WHERE a.job_id=? AND a.status<>'withdrawn' AND u.status<>'deleted'",[$jobId])->total;
        return ['job'=>$job,'applicants'=>$rows,'total'=>(int)$total,'expires_at'=>$session['expires_at']];
    }
    public function cv($session,$job,$application){
        $row=$this->one("SELECT a.cv_url FROM applications a JOIN jobs j ON j.job_id=a.job_id JOIN initkey u ON u.user_id=a.teacher_id WHERE j.school_id=? AND j.job_id=? AND j.application_type='B' AND j.status IN ('open','published','closed') AND a.application_id=? AND a.status<>'withdrawn' AND u.status<>'deleted'",[$session['school_id'],$job,$application]);
        if(!$row||!preg_match('~^/uploads/cvs/([A-Za-z0-9_.-]+\.(?:pdf|docx?|PDF|DOCX?))$~D',(string)$row->cv_url,$m))throw new DomainException('CV unavailable');
        $base=realpath(dirname(__DIR__,2).'/uploads/cvs');
        if(!$base)throw new DomainException('CV unavailable');
        $path=realpath($base.DIRECTORY_SEPARATOR.$m[1]);
        if(!$path||strpos($path,$base.DIRECTORY_SEPARATOR)!==0||!is_file($path))throw new DomainException('CV unavailable');
        return $path;
    }
    public function revoke($schoolId){
        return $this->tx(function()use($schoolId){
            $g=$this->one('SELECT grant_id FROM school_guest_grants WHERE school_id=? FOR UPDATE',[$schoolId]);if(!$g)return false;
            $this->q("UPDATE school_guest_grants SET status='revoked',revoked_at=UTC_TIMESTAMP() WHERE grant_id=?",[$g->grant_id]);
            $this->q("UPDATE guest_sessions SET revoked_at=UTC_TIMESTAMP() WHERE grant_id=? AND revoked_at IS NULL",[$g->grant_id]);
            $this->q("UPDATE guest_access_links SET revoked_at=UTC_TIMESTAMP() WHERE grant_id=? AND revoked_at IS NULL",[$g->grant_id]);return true;
        });
    }
    public function logout($session){$this->q('UPDATE guest_sessions SET revoked_at=UTC_TIMESTAMP() WHERE session_id=?',[$session['sid']]);}
}
