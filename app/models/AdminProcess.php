<?php
/** Strict metadata only. Never store request/response payloads, credentials, code or URLs. */
class AdminProcess {
    private static $current = null;
    private static $db = null;
    private static $committed = false;
    private static $finished = false;
    public static function id(){ return self::$current; }
    public static function start($actor,$action,$entity=null){
        self::$db=DatabaseConnection::get();self::$finished=false;self::$committed=false;
        $id='PRC-'.bin2hex(random_bytes(16));
        $db=self::$db;
        $db->beginTransaction();
        try{
            $st=$db->prepare('INSERT INTO admin_processes(process_id,actor_id,action,entity_id) VALUES(?,?,?,?)');
            $st->execute([$id,$actor,$action,self::safeId($entity)]);
            self::append($db,$id,'started');
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        self::$current=$id;
        register_shutdown_function(function(){
            if(!self::$finished){
                try{
                    if(self::$db->inTransaction())self::$db->rollBack();
                    self::append(self::$db,self::$current,self::$committed?'interrupted':'outcome_unknown');
                }catch(Throwable $e){error_log('Admin process finalization unavailable');}
            }
        });
    }
    private static function safeId($s){
        return is_string($s)&&preg_match('/^[A-Za-z0-9_-]{1,300}$/D',$s)?$s:null;
    }
    public static function append($db,$id,$type,$http=null){
        $st=$db->prepare('INSERT INTO admin_process_events(process_id,event_type,http_status) VALUES(?,?,?)');
        $st->execute([$id,$type,$http]);
    }
    public static function effect($db,$batch,$related=null,$reversed=false){
        if(!self::$current||self::$finished)return;
        $st=$db->prepare('UPDATE admin_processes SET batch_id=?,related_process_id=? WHERE process_id=?');
        $st->execute([self::safeId($batch),self::safeId($related),self::$current]);
        self::append($db,self::$current,$reversed?'reversed':'committed');
    }
    public static function committed(){self::$committed=true;}
    public static function finish($success,$status,$data=null){
        if(!self::$current||self::$finished)return;
        $db=self::$db;
        try{
            if($db->inTransaction()){$db->rollBack();$success=false;$status=500;}
            $batch=is_array($data)?self::safeId($data['batch_id']??null):null;
            $entity=is_array($data)?self::safeId($data['school_id']??$data['invitation_id']??$data['job_id']??null):null;
            $db->beginTransaction();
            if($batch||$entity){
                $st=$db->prepare('UPDATE admin_processes SET batch_id=COALESCE(?,batch_id),entity_id=COALESCE(?,entity_id) WHERE process_id=?');
                $st->execute([$batch,$entity,self::$current]);
            }
            if($success&&is_array($data)&&($data['delivery']??null)==='failed')self::append($db,self::$current,'delivery_failed');
            // A 5xx does not prove no side effects. Client disconnects do not undo committed changes.
            self::append($db,self::$current,$success?'completed':($status>=500?'outcome_unknown':'failed'),$status);
            $db->commit();self::$finished=true;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log('Admin process finalization unavailable');}
    }
    public static function observe($db,$actor,$events){
        if(!is_array($events)||count($events)>50)throw new DomainException('Invalid client observation batch');
        $allowed=['managed_batch_draft','managed_school_draft','admin_request'];
        $states=['client_started','client_cancelled','client_submitted','client_interrupted','client_reviewed','client_network_unknown'];
        foreach($events as $event){
            if(!is_array($event)||!in_array($event['action']??null,$allowed,true)||!in_array($event['state']??null,$states,true)
                ||!preg_match('/^[a-f0-9-]{36}$/D',(string)($event['id']??''))||!preg_match('/^[a-f0-9-]{36}$/D',(string)($event['event_id']??'')))throw new DomainException('Invalid client observation');
            $id='OBS-'.substr(hash('sha256',$actor.':'.$event['id']),0,32);
            $eventId=hash('sha256',$actor.':'.$event['event_id']);
            $related=self::safeId($event['process_id']??null);
            $db->beginTransaction();
            try{
                $batch=null;
                if($related){$st=$db->prepare('SELECT batch_id FROM admin_processes WHERE process_id=? AND actor_id=?');$st->execute([$related,$actor]);$r=$st->fetch(PDO::FETCH_ASSOC);if(!$r)$related=null;else $batch=$r['batch_id'];}
                $st=$db->prepare('INSERT IGNORE INTO admin_processes(process_id,actor_id,action,batch_id,related_process_id) VALUES(?,?,?,?,?)');
                $st->execute([$id,$actor,'client:'.$event['action'],$batch,$related]);
                if($related){$st=$db->prepare('UPDATE admin_processes SET related_process_id=?,batch_id=? WHERE process_id=? AND actor_id=?');$st->execute([$related,$batch,$id,$actor]);}
                $st=$db->prepare('INSERT IGNORE INTO admin_process_events(process_id,event_type,client_event_id) VALUES(?,?,?)');$st->execute([$id,$event['state'],$eventId]);
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        }
        return ['accepted'=>count($events)];
    }
    public static function listing($db,$search,$page){
        $page=max(1,min(100000,(int)$page));$offset=($page-1)*20;
        $search=substr(trim((string)$search),0,300);
        $params=[];$where='';
        if($search!==''){
            $where=' WHERE (p.process_id LIKE ? OR p.batch_id LIKE ? OR p.entity_id LIKE ? OR p.actor_id LIKE ? OR p.action LIKE ? OR EXISTS(SELECT 1 FROM admin_process_events f WHERE f.process_id=p.process_id AND f.event_type LIKE ?))';
            $params=array_fill(0,6,'%'.$search.'%');
        }
        $st=$db->prepare('SELECT COUNT(*) FROM admin_processes p'.$where);$st->execute($params);$total=(int)$st->fetchColumn();
        $st=$db->prepare('SELECT p.*,b.reversed_at FROM admin_processes p LEFT JOIN job_batches b ON b.batch_id=p.batch_id'.$where.' ORDER BY p.started_at DESC,p.process_id DESC LIMIT 20 OFFSET '.$offset);
        $st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
        $events=$db->prepare('SELECT event_type,http_status,created_at FROM admin_process_events WHERE process_id=? ORDER BY event_id');
        foreach($rows as &$row){$events->execute([$row['process_id']]);$row['events']=$events->fetchAll(PDO::FETCH_ASSOC);
            $row['status']=end($row['events'])['event_type']??'started';
        }
        unset($row);
        return ['items'=>$rows,'total'=>$total,'page'=>$page,'last_page'=>max(1,(int)ceil($total/20))];
    }
}
