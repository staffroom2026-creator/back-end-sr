// Actual PHP HTTP routes against a disposable schema; no real email or upload requests.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),{spawn,spawnSync}=require('node:child_process'),assert=require('node:assert/strict');
const schema=process.argv[2]||'';
if(!/^sr_onboarding_fixture_[0-9]{4,14}$/.test(schema)||fs.existsSync(path.join(process.cwd(),'.env')))throw Error('Use a synthetic schema and a checkout without a private .env');
const phpExe=process.env.PHP_EXE||'C:\\xampp\\php\\php.exe',tag=crypto.randomBytes(5).toString('hex');
const seedCode="<?php\n$s=getenv('SR_HTTP_FIXTURE');$tag=getenv('SR_HTTP_TAG');\nif(!preg_match('/^sr_onboarding_fixture_[0-9]{4,14}$/D',$s)||!preg_match('/^[a-f0-9]{10}$/D',$tag))exit(1);\n$p=new PDO('mysql:host=127.0.0.1;dbname='.$s.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);\nforeach(['claimant','creator'] as $person){\n$id='http-'.$person.'-'.$tag;$email=$id.'@example.invalid';\n$p->prepare(\"INSERT INTO initkey(user_id,first_name,last_name,full_name,name,terms,email,phone,password,role,status,active,email_verified_at) VALUES (?,'Synthetic','HTTP','Synthetic HTTP','Synthetic HTTP','yes',?,'123456789',?,'user','active',1,NOW())\")->execute([$id,$email,password_hash('Synthetic!Password9',PASSWORD_DEFAULT)]);\n$p->prepare(\"INSERT INTO school_onboarding_intents(user_id) VALUES (?)\")->execute([$id]);$out[$person]=$email;\n}\n$schoolId='SCH-HTTP-'.$tag;$schoolName='Fixture HTTP Academy '.$tag;\n$p->prepare(\"INSERT INTO schools(school_id,profile_id,school_name,school_type,email,phone,country,state,lga,address,setup_completed) VALUES(?,?,?,'private',?,'123456789','Nigeria','Edo','Benin City','Synthetic road',1)\")->execute([$schoolId,hash('sha256',$tag),$schoolName,'fixture-school-'.$tag.'@example.invalid']);\necho json_encode($out+compact('schoolId','schoolName'));\n";
const seed=spawnSync(phpExe,[],{input:seedCode,encoding:'utf8',env:{...process.env,SR_HTTP_FIXTURE:schema,SR_HTTP_TAG:tag}});
if(seed.status!==0)throw Error('Synthetic seed failed '+seed.stderr);
const fixture=JSON.parse(seed.stdout);
const env={...process.env,DB_HOST:'127.0.0.1',DB_USER:'root',DB_PASS:'',DB_NAME:schema,JWT_SECRET:'synthetic-onboarding-http-secret-01234567890123456789',APP_ENV:'local',MAIL_HOST:'127.0.0.1',MAIL_PORT:'1',MAIL_USERNAME:'fake@example.invalid',MAIL_PASSWORD:'fixture-only',MAIL_FROM_ADDRESS:'fake@example.invalid'};
const root='http://127.0.0.1:8199', php=spawn(phpExe,['-S','127.0.0.1:8199','-t','public','public/index.php'],{cwd:process.cwd(),env,stdio:['ignore','pipe','pipe']});
let log='';php.stderr.on('data',b=>log+=b);
async function req(url,method='GET',body,token,expected=200){
 const res=await fetch(root+url,{method,headers:{...(body?{'Content-Type':'application/json'}:{}),...(token?{Authorization:'Bearer '+token}:{})},body:body?JSON.stringify(body):undefined});
 const j=await res.json().catch(()=>({}));if(res.status!==expected)throw Error(method+' '+url+' wanted '+expected+' got '+res.status+' '+JSON.stringify(j));return j.data??j;
}
(async()=>{try{
 for(let n=0;n<40;n++){try{await fetch(root+'/health');break;}catch{await new Promise(r=>setTimeout(r,250));}}
 await req('/api/schools?search=HTTP','GET',undefined,undefined,401);
 const login=async email=>req('/api/auth/login','POST',{email,password:'Synthetic!Password9'});
 let a=await login(fixture.claimant);assert.equal(a.user.role,'user');assert.equal(a.user.school_onboarding.state,'search');
 let found=await req('/api/schools?search='+encodeURIComponent(fixture.schoolName),'GET',undefined,a.token);
 assert.equal(found.schools.length,1);assert.equal(found.schools[0].claimed,false);assert.equal(found.schools[0].email,undefined);
 const c=await req('/api/schools/'+fixture.schoolId+'/claim','POST',{administrator_role:'Principal'},a.token,202);
 let me=await req('/api/profiles/me','GET',undefined,a.token);assert.equal(me.user.school_onboarding.claim_id,c.claim_id);assert.equal(me.user.role,'user');
 console.log('PASS HTTP: login, protected search, claim route and persisted pending receipt');
 let b=await login(fixture.creator);
 const payload={school_name:'New HTTP School '+tag,school_type:'private',country:'Nigeria',state:'Edo',lga:'Benin City',address:'Synthetic road',phone:'123456789',email:'newschool-'+tag+'@example.invalid',administrator_role:'Principal'};
 const created=await req('/api/schools','POST',payload,b.token,201);
 me=await req('/api/profiles/me','GET',undefined,b.token);assert.equal(me.user.role,'school');assert.equal(me.user.school_id,created.school_profile.school_id);
 const retry=await req('/api/schools','POST',payload,b.token,201);assert.equal(retry.school_profile.school_id,me.user.school_id);
 console.log('PASS HTTP: matched frontend create contract and same-token membership refresh/retry');
}catch(e){console.error(e.message,log.slice(-2000));process.exitCode=1;}finally{php.kill();}})();
