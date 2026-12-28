const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),{spawn}=require('node:child_process'),assert=require('node:assert/strict');
const base=process.cwd(),fixture=path.join(base,'staffroom_api_managed_http_fixture'),outbox=path.join(fixture,'synthetic-outbox.jsonl');
const secret='synthetic-only-test-authorization-secret-0123456789',guestSecret='synthetic-only-guest-secret-01234567890123456789';
const b64=x=>Buffer.from(JSON.stringify(x)).toString('base64url');
function jwt(id,role){const h=b64({typ:'JWT',alg:'HS256'}),p=b64({user_id:id,role,exp:Math.floor(Date.now()/1000)+900});return h+'.'+p+'.'+crypto.createHmac('sha256',secret).update(h+'.'+p).digest('base64url');}
const env={...process.env,DB_HOST:'127.0.0.1',DB_USER:'root',DB_PASS:'',DB_NAME:'sr_managed_fixture_1228',JWT_SECRET:secret,GUEST_ACCESS_SECRET:guestSecret,GUEST_FRONTEND_ORIGIN:'https://fixture.example.invalid',APP_ENV:'local',SR_SYNTHETIC_OUTBOX:outbox};
const php=spawn('C:\\xampp\\php\\php.exe',['-S','127.0.0.1:8198','-t','public','router.php'],{cwd:fixture,env,stdio:['ignore','pipe','pipe']});
let log='';php.stderr.on('data',b=>log+=b);
const root='http://127.0.0.1:8198',auth='Bearer '+jwt('test-operator','police');let cookies={};
function cookieStr(){return Object.entries(cookies).map(([k,v])=>k+'='+v).join('; ');}
async function req(url,method='GET',body,admin=false,useCookies=false,expected=200){
 const r=await fetch(root+url,{method,headers:{...(body?{'Content-Type':'application/json'}:{}),...(admin?{Authorization:auth}:{}),...(useCookies?{Cookie:cookieStr()}:{})},body:body?JSON.stringify(body):undefined});
 if(useCookies)for(const c of r.headers.getSetCookie()){const [pair]=c.split(';');const index=pair.indexOf('=');cookies[pair.slice(0,index)]=pair.slice(index+1);}
 const json=await r.json().catch(()=>({}));if(r.status!==expected)throw Error(method+' '+url+' expected '+expected+' got '+r.status+' '+JSON.stringify(json));
 return json.data??json;
}
const wait=ms=>new Promise(r=>setTimeout(r,ms));
function mail(){return fs.existsSync(outbox)?fs.readFileSync(outbox,'utf8').trim().split('\n').filter(Boolean).map(JSON.parse):[];}
(async()=>{try{
 for(let i=0;i<30;i++){try{await fetch(root+'/health');break;}catch{await wait(300);}}
 const role=await req('/api/internal-admin/me','GET',undefined,true);
 assert.equal(role.is_super_admin,true);console.log('PASS HTTP: actual internal admin auth and permissions route');
 const tail=crypto.randomBytes(4).toString('hex'),school={school_name:'HTTP Fixture '+tail,school_type:'secondary',email:'http-'+tail+'@example.invalid',state:'Edo',lga:'Benin',country:'Nigeria',address:'Fictional',authority_confirmed:true};
 const a=await req('/api/internal-admin/managed-schools','POST',school,true,false,201);
 const b=await req('/api/internal-admin/managed-schools','POST',{...school,school_name:'HTTP Other '+tail,email:'other-'+tail+'@example.invalid'},true,false,201);
 const job={title:'Fixture Teacher',description:'Synthetic opening for HTTP test only',role_type:'Maths',employment_type:'full-time',location:'Benin',application_deadline:new Date(Date.now()+86400000*30).toISOString().slice(0,10)};
 const p=await req('/api/internal-admin/job-batches','POST',{school_id:a.school_id,request_key:crypto.randomUUID(),authority_confirmed:true,jobs:[job,job]},true,false,201);
 const q=await req('/api/internal-admin/job-batches','POST',{school_id:b.school_id,request_key:crypto.randomUUID(),authority_confirmed:true,jobs:[job]},true,false,201);
 assert.equal(p.delivery,'sent');assert.equal(p.job_ids.length,2);console.log('PASS HTTP: independent school creation and actual batch publication route with mail sink');
 const token=mail().find(m=>m.to===school.email).body.match(/#([a-f0-9]{64})/)[1];
 await req('/api/guest-school/vacancies','GET',undefined,false,true,401);
 const c=await req('/api/guest-school/challenge','POST',{token},false,true);
 const msg=mail().filter(m=>m.to===school.email).at(-1);const code=msg.body.match(/<strong>(\d{6})<\/strong>/)[1];
 assert.ok(cookies.sr_guest_browser);
 await req('/api/guest-school/verify','POST',{token,challenge_id:c.challenge_id,code},false,true);
 assert.ok(cookies.sr_guest_session);
 const v=await req('/api/guest-school/vacancies','GET',undefined,false,true);
 assert.equal(v.total,2);assert.equal(v.school_name,a.school_name);
 await req('/api/guest-school/vacancies/'+q.job_ids[0]+'/applicants','GET',undefined,false,true,422);
 const x=await req('/api/guest-school/vacancies/'+p.job_ids[0]+'/applicants','GET',undefined,false,true);assert.equal(x.total,0);
 console.log('PASS HTTP: OTP/browser cookies, school-scoped vacancy/applicant routes, cross-school request denied');
 const prev={...cookies};delete cookies.sr_guest_browser;await req('/api/guest-school/vacancies','GET',undefined,false,true,401);cookies=prev;
 await req('/api/internal-admin/managed-schools/'+a.school_id+'/guest-access','DELETE',undefined,true);
 await req('/api/guest-school/vacancies','GET',undefined,false,true,401);
 console.log('PASS HTTP: stolen session cookie alone and post-revocation access denied');
 // Teacher's actual application requirements and submit endpoints. No real CV or email.
 const teacherAuth='Bearer '+jwt('managed-http-teacher','teacher');
 const tr=await fetch(root+'/api/applications/apply/'+q.job_ids[0],{headers:{Authorization:teacherAuth}});assert.equal(tr.status,200,JSON.stringify(await tr.json()));
 const ar=await fetch(root+'/api/applications/apply/'+q.job_ids[0],{method:'POST',headers:{Authorization:teacherAuth,'Content-Type':'application/json'},body:JSON.stringify({cover_letter:'Synthetic application cover letter for HTTP route verification only.'})});assert.equal(ar.status,201,JSON.stringify(await ar.json()));
 console.log('PASS HTTP: teacher can apply to the Staffroom Type B job via existing endpoint');
 }catch(e){console.error(e.message);console.error(log.slice(-3500));process.exitCode=1;}finally{php.kill();}})();