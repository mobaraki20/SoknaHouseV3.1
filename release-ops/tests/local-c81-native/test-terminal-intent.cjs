const vm=require('node:vm'), fs=require('node:fs'), assert=require('node:assert/strict');
const src=fs.readFileSync(require('node:path').resolve(__dirname,'../../../apps/local/public/assets/staff-app/local-runtime-adapter.js'),'utf8');
const key='sokna.local.order-intent.v1:http://localhost/staff/api.php:user:1:7';
const id='local-order-'+'a'.repeat(32),other='local-order-'+'b'.repeat(32);
const result={order_id:51,order_number:9,session_id:11,draft_id:21,draft_version:3,total_amount:5000,success:true};
const record={v:1,actor:'user:1',table_id:7,intent_id:id,phase:'committed',result};
let passed=0;
async function run(name,proof,expected,options={}){
 const data=new Map([[key,JSON.stringify(record)]]),calls=[];let lock=true;const localStorage={getItem:k=>data.get(k)??null,setItem:(k,v)=>data.set(k,v),removeItem:k=>data.delete(k)};
 let hall;const runtime={appPath:p=>p,register:(n,v)=>{if(n==='hall')hall=v},json:async(u,opt)=>{calls.push([u,opt]);if(opt?.method==='POST')return{success:true};if(options.race)data.set(key,JSON.stringify({...record,intent_id:other}));if(options.throw)throw Error('network');return{success:true,terminal:proof}}};
 const context={window:{SoknaStaffRuntime:runtime},document:{body:{dataset:{projectionId:'user:1'}},baseURI:'http://localhost/',querySelector:()=>null},URL,localStorage,sessionStorage:localStorage,navigator:{locks:{request:async(k,work)=>{assert.equal(k,key);if(options.lockFail)throw Error('storage');return work()}}},console};vm.runInNewContext(src,context);
 const out=await hall.orderTransport.completeTerminalReadback(7,options.pending||record);assert.equal(out,expected,name);assert.equal(data.has(key),!expected,name+' storage');
 if(options.race)assert.equal(JSON.parse(data.get(key)).intent_id,other);assert.equal(calls.filter(([u,o])=>o?.method==='POST'&&JSON.parse(o.body).action==='draft_finalize_intent').length,0);
 if(!expected)assert.equal(calls.filter(([u,o])=>o?.method==='POST').length,0);passed++;console.log('PASS',name);
}
const proof={state:'moved',intent_id:id,table_id:7,result};
(async()=>{await run('exact moved',proof,'moved');await run('exact cancelled',{...proof,state:'cancelled'},'cancelled');await run('exact closed',{...proof,state:'closed'},'closed');await run('missing',null,null);await run('wrong intent',{...proof,intent_id:other},null);await run('wrong table',{...proof,table_id:8},null);await run('wrong state',{...proof,state:'pending'},null);for(const k of ['order_id','order_number','session_id','draft_id','draft_version'])await run('wrong '+k,{...proof,result:{...result,[k]:999}},null);await run('late proof successor',proof,null,{race:true});await run('network error',proof,null,{throw:true});await run('lock failure',proof,null,{lockFail:true});await run('unknown pending',proof,null,{pending:{...record,phase:'pending'}});console.log(passed+'/'+passed+' PASS component mock storage/network; not native');})().catch(e=>{console.error(e);process.exitCode=1});
