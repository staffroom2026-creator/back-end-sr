<?php
/**
 * CLI only. Requires an EMPTY, disposable local database named sr_synthetic;
 * set SR_FIXTURE_PORT and SR_FIXTURE_PASSWORD for the sr_test account.
 * Real migration, registered actions, controller and model. No SMTP or real users.
 */
if (PHP_SAPI !== 'cli' || !getenv('SR_FIXTURE_PASSWORD')) exit(2);
$port = (int)getenv('SR_FIXTURE_PORT');
if ($port < 1 || $port > 65535) exit(2);
$db = new PDO("mysql:host=127.0.0.1;port=$port;dbname=sr_synthetic;charset=utf8mb4", 'sr_test', getenv('SR_FIXTURE_PASSWORD'), [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false
]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'sr_synthetic' || $db->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Requires an empty sr_synthetic fixture.');
}
require_once __DIR__.'/../app/models/Interview.php';
require_once __DIR__.'/../app/controllers/Interviews.php';
$routes = require __DIR__.'/../routes/api.php';

class RoleMiddleware
{
    static $actor;
    public static function allow($roles)
    {
        if (!in_array(self::$actor->role,(array)$roles,true)) throw new RuntimeException('Role denied.');
        return self::$actor;
    }
}
class Controller
{
    static $body;
    public function getData($strict) { return self::$body; }
    public function model($name)
    {
        global $db;
        if ($name==='Interview') return new Interview($db);
        if (in_array($name,['Application','Feature','User'],true)) return $this;
        throw new RuntimeException("Unexpected model $name");
    }
    public function getById($id)
    {
        global $db;
        $stmt = $db->prepare('SELECT teacher_id teacher_user_id, school_id school_user_id FROM applications JOIN jobs USING(job_id) WHERE application_id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_OBJ);
    }
    public function createNotification(...$args) {}
    public function createSchoolNotification(...$args) {}
    public function findById($id) { return false; }
}
class ResponseHelper
{
    static $result;
    static function success($message,$data,$code=200,$extra=[]) { self::$result = [$code,$data]; }
    static function error($message,$code) { self::$result = [$code,$message]; }
}
$checks = 0;
function checkInterview($ok,$label) {
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++;
}
function callInterview($route,$actor,$id=null,$body=[],$expected=200) {
    global $routes;
    [$name,$method] = explode('@',$routes[$route]['action']);
    checkInterview($name==='InterviewController' && in_array('auth',$routes[$route]['middleware'],true),'Missing protected route');
    RoleMiddleware::$actor = $actor;
    Controller::$body = $body;
    ResponseHelper::$result = null;
    $_SERVER['REQUEST_METHOD'] = explode(' ',$route)[0];
    (new Interviews())->$method($id);
    [$code,$data] = ResponseHelper::$result;
    checkInterview($code===$expected, "$route expected $expected, got $code ".(is_string($data)?$data:''));
    return $data;
}

$created = [];
try {
    $id = 'VARCHAR(300) COLLATE utf8mb4_unicode_ci';
    $tables = [
        'schools'=>"school_id $id PRIMARY KEY, school_name TEXT, logo_url TEXT, is_verified TINYINT, lga TEXT, state TEXT",
        'initkey'=>"user_id $id PRIMARY KEY, full_name TEXT, role VARCHAR(20), status VARCHAR(20), active TINYINT, deleted_at TIMESTAMP NULL",
        'teacher_profiles'=>"user_id $id PRIMARY KEY, profile_visibility VARCHAR(20)",
        'jobs'=>"job_id $id PRIMARY KEY, school_id $id, title TEXT, status VARCHAR(20), description TEXT, responsibilities TEXT, requirements TEXT",
        'applications'=>"application_id $id PRIMARY KEY, job_id $id, teacher_id $id, status VARCHAR(30), rejection_message TEXT",
        'teacher_invitations'=>"invitation_id $id PRIMARY KEY, teacher_user_id $id, school_user_id $id, job_id $id, status VARCHAR(30),
            message TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NULL",
        'application_interviews'=>"interview_id $id PRIMARY KEY, application_id $id NOT NULL, school_user_id $id NOT NULL,
            interview_date DATE, interview_time TIME, interview_type VARCHAR(20), venue TEXT, meeting_link TEXT, instructions TEXT,
            candidate_message TEXT, template_name TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            status ENUM('scheduled','completed','cancelled') DEFAULT 'scheduled',
            teacher_response ENUM('pending','accepted','declined','reschedule_requested') DEFAULT 'pending',
            proposed_date DATE, proposed_time TIME, response_message TEXT,
            FOREIGN KEY (school_user_id) REFERENCES schools(school_id),
            FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE ON UPDATE CASCADE"
    ];
    foreach ($tables as $name=>$columns) {
        $db->exec("CREATE TABLE $name ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $created[] = $name;
    }
    $db->exec("INSERT INTO schools (school_id,school_name,logo_url) VALUES ('s','Test School',NULL),('other','Other School',NULL)");
    $db->exec("INSERT INTO jobs (job_id,school_id,title,status) VALUES ('j','s','Maths','open'),('j2','other','Science','open')");
    $db->exec("INSERT INTO initkey VALUES ('t','Example','teacher','active',1,NULL),('x','Private','teacher','active',1,NULL)");
    $db->exec("INSERT INTO teacher_profiles VALUES ('t','schools'),('x','private')");
    $db->exec("INSERT INTO applications VALUES ('a','j','t','shortlisted',NULL)");
    $db->exec("INSERT INTO teacher_invitations (invitation_id,teacher_user_id,school_user_id,job_id,status)
        VALUES ('i','t','s','j','sent'),('i2','x','other','j2','declined')");
    $db->exec("INSERT INTO application_interviews (interview_id,application_id,school_user_id,interview_date,interview_time,teacher_response,proposed_date,proposed_time)
        VALUES ('legacy','a','s','2038-02-10','10:00','reschedule_requested','2038-02-20','18:00')");
    $migration = file_get_contents(__DIR__.'/../database/migrations/2027_01_01_interview_workflow.sql');
    foreach (explode(';',preg_replace('/^--.*$/m','',$migration)) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
    $school = (object)['role'=>'school','school_id'=>'s','user_id'=>'admin'];
    $other = (object)['role'=>'school','school_id'=>'other','user_id'=>'s'];
    $teacher = (object)['role'=>'teacher','user_id'=>'t'];
    $stranger = (object)['role'=>'teacher','user_id'=>'x'];
    $list = 'GET /api/recruitment-history';
    $create = 'POST /api/teachers/{userId}/interview';
    $response = 'POST /api/interviews/{interviewId}/response';
    $fromApp = 'POST /api/applications/{id}/interview';
    $history = callInterview($list,$teacher);
    checkInterview($history['interviews'][0]['proposed_by']==='teacher','Legacy proposal was lost');
    checkInterview(array_column($history['invitations'],'invitation_id')===['i'],'Wrong teacher invitations');
    checkInterview(array_column(callInterview($list,$other)['invitations'],'invitation_id')===['i2'],'Wrong school invitations');
    $date = gmdate('Y-m-d',time()+86400*3);
    $body = ['job_id'=>'j','interview_date'=>$date,'interview_time'=>'14:00','interview_type'=>'virtual',
        'meeting_link'=>'https://example.invalid/call','contact_name'=>'Test School','duration'=>45,'school_id'=>'other'];
    callInterview($create,$other,'t',$body,404);
    callInterview($create,$school,'x',$body,404);
    callInterview($create,$school,'t',['meeting_link'=>'javascript:test']+$body,400);
    callInterview($create,$school,'t',['interview_date'=>'2020-01-01']+$body,400);
    callInterview($create,$school,'t',['interview_date'=>'2031-02-29']+$body,400);
    $direct = callInterview($create,$school,'t',$body,201)['interview'];
    $iid = $direct['interview_id'];
    checkInterview($direct['application_id']===null && $direct['school_id']==='s' && $direct['teacher_user_id']==='t','Wrong direct target');
    checkInterview((int)$db->query('SELECT COUNT(*) FROM applications')->fetchColumn()===1,'Unexpected new application');
    callInterview($create,$school,'t',$body,409);
    $_GET=['limit'=>1,'page'=>1];
    $p1=callInterview($list,$teacher);
    $_GET['page']=2;
    $p2=callInterview($list,$teacher);
    checkInterview($p1['has_more'] && !$p2['has_more'] && $p1['interviews'][0]['interview_id']!==$p2['interviews'][0]['interview_id'],'Pagination failed');
    $_GET=[];
    checkInterview(!callInterview($list,$other)['interviews'] && !callInterview($list,$stranger)['interviews'],'History leaked');
    $accept = ['action'=>'accept','version'=>1];
    callInterview($response,$other,$iid,$accept,404);
    callInterview($response,$stranger,$iid,$accept,404);
    callInterview($response,$school,$iid,$accept,400);
    callInterview($response,$teacher,$iid,['action'=>'cancel','version'=>1],400);
    callInterview($response,$teacher,$iid,$accept);
    callInterview($response,$teacher,$iid,$accept,409);
    $request = ['action'=>'request_another_time','proposed_date'=>$date,'proposed_time'=>'16:00'];
    callInterview($response,$teacher,$iid,$request+['version'=>2]);
    $withdraw=callInterview($response,$teacher,$iid,['action'=>'withdraw_reschedule_request','version'=>3])['interview'];
    checkInterview($withdraw['teacher_response']==='accepted' && !$withdraw['proposed_by'],'Withdrawal lost confirmation');
    callInterview($response,$teacher,$iid,$request+['version'=>4]);
    callInterview($response,$school,$iid,['action'=>'propose_time','version'=>5,'proposed_time'=>'17:30']+$request);
    $new=callInterview($response,$teacher,$iid,['action'=>'accept_proposed_time','version'=>6,'proposed_time'=>'23:59'])['interview'];
    checkInterview($new['interview_time']==='17:30:00' && !$new['proposed_by'],'Proposal time was not authoritative');
    callInterview($response,$school,$iid,['action'=>'propose_time','version'=>7]+$request);
    $kept=callInterview($response,$teacher,$iid,['action'=>'keep_current_time','version'=>8])['interview'];
    checkInterview($kept['interview_time']==='17:30:00' && $kept['teacher_response']==='accepted','Could not keep time');
    callInterview($response,$teacher,$iid,$request+['version'=>9]);
    callInterview($response,$school,$iid,['action'=>'decline_reschedule','version'=>10]);
    callInterview($response,$teacher,$iid,$request+['version'=>11]);
    $approved=callInterview($response,$school,$iid,['action'=>'approve_reschedule','version'=>12])['interview'];
    checkInterview($approved['interview_time']==='16:00:00','School approval failed');
    callInterview($response,$school,$iid,['action'=>'mark_held','version'=>13],409);
    $cancelled=callInterview($response,$school,$iid,['action'=>'cancel','version'=>13])['interview'];
    checkInterview($cancelled['status']==='cancelled','Cancellation failed');
    callInterview($response,$teacher,$iid,['action'=>'accept','version'=>14],409);
    callInterview($fromApp,$other,'a',$body,404);
    $app=callInterview($fromApp,$school,'a',$body,201);
    checkInterview($app['application_id']==='a' && $app['application_status']==='interviewing','Applicant interview not persisted');
    $db->exec("UPDATE application_interviews SET interview_date='2020-05-01' WHERE interview_id='legacy'");
    callInterview($response,$teacher,'legacy',['action'=>'withdraw_reschedule_request','version'=>1]);
    $held=callInterview($response,$school,'legacy',['action'=>'mark_held','version'=>2])['interview'];
    checkInterview($held['status']==='completed','Outcome missing');
    $declined=callInterview('POST /api/applications/{id}/interview/response',$teacher,'a',['action'=>'decline']);
    checkInterview($declined['teacher_response']==='declined','Legacy response failed');
    $after=callInterview($list,(object)['role'=>'school','user_id'=>'replacement','school_id'=>'s']);
    checkInterview(count($after['interviews'])===3 && count($after['invitations'])===1,'School handover lost history');
    // Pending teachers must explicitly accept. Keeping the original time is not consent.
    $early=callInterview($create,$school,'t',['interview_time'=>'10:00']+$body,201)['interview']['interview_id'];
    $offer=['action'=>'propose_time','proposed_date'=>$date,'proposed_time'=>'14:00'];
    callInterview($response,$school,$early,$offer+['version'=>1]);
    $pending=callInterview($response,$teacher,$early,['action'=>'keep_current_time','version'=>2])['interview'];
    checkInterview($pending['teacher_response']==='pending' && $pending['interview_time']==='10:00:00','Keep wrongly confirmed interview');
    callInterview($response,$teacher,$early,$request+['version'=>3]);
    $pending=callInterview($response,$teacher,$early,['action'=>'withdraw_reschedule_request','version'=>4])['interview'];
    checkInterview($pending['teacher_response']==='pending','Withdraw wrongly confirmed interview');
    callInterview($response,$school,$early,$offer+['version'=>5]);
    callInterview($response,$teacher,$early,['action'=>'accept_proposed_time','version'=>6]);
    foreach ([$school,$teacher] as $actor) {
        $byId=array_column(callInterview($list,$actor)['interviews'],null,'interview_id');
        checkInterview($byId[$early]['interview_time']==='14:00:00' && $byId[$early]['teacher_response']==='accepted'
            && $byId[$early]['timezone']==='Africa/Lagos', 'Both dashboards must see approved time and original ID');
    }
    $db->exec("UPDATE application_interviews SET interview_date='2020-01-01' WHERE interview_time='14:00:00'");
    $missed=callInterview($response,$school,$early,['action'=>'mark_no_show','version'=>7])['interview'];
    checkInterview($missed['status']==='no_show','Missing no-show outcome');
    checkInterview(!$db->inTransaction(),'Transaction not closed');
    echo "Interview workflow: $checks checks passed.\n";
} finally {
    foreach (array_reverse($created) as $table) $db->exec("DROP TABLE $table");
}
