import fs from 'node:fs';

const folder=process.env.SIMPLEDEVIS_QUALIFICATION_DIR;
const routes=JSON.parse(fs.readFileSync(folder+'/routes.json','utf8'));
const target=await fetch('http://127.0.0.1:48753/json/new?about:blank',{method:'PUT'}).then(response=>response.json());
const ws=new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
let id=0;
const pending=new Map();
let stage;
let nextLoad;
ws.addEventListener('message',event=>{
    const packet=JSON.parse(event.data);
    if(packet.id){
        const pair=pending.get(packet.id);
        if(pair){pending.delete(packet.id);packet.error?pair.reject(packet.error):pair.resolve(packet.result);}
        return;
    }
    if(packet.method==='Page.loadEventFired'&&nextLoad)nextLoad();
    if(!stage)return;
    if(packet.method==='Runtime.exceptionThrown'){
        stage.errors.push(packet.params.exceptionDetails.exception?.description?.split('\n')[0]??packet.params.exceptionDetails.text);
    }
    if(packet.method==='Network.responseReceived'){
        const {type,response}=packet.params;
        if(type==='Document')stage.status=response.status;
        if(response.url.startsWith('http://127.0.0.1:48752/build/')&&response.status>=400)stage.assets.push(response.status);
    }
});
function send(method,params={}){
    return new Promise((resolve,reject)=>{
        pending.set(++id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));
    });
}
async function visit(url) {
    if(!url.startsWith('http://127.0.0.1:48752/'))throw Error('Origin outside fixture');
    const loaded=new Promise((resolve,reject)=>{
        const timer=setTimeout(()=>reject(Error('Page load delayed: '+url)),10000);
        nextLoad=()=>{clearTimeout(timer);nextLoad=null;resolve();};
    });
    await send('Page.navigate',{url});
    await loaded;
}
async function evaluate(expression){
    const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
    if(result.exceptionDetails)throw new Error(result.exceptionDetails.text);
    return result.result.value;
}
await send('Page.enable');
await send('Runtime.enable');
await send('Network.enable');
await send('Network.setBlockedURLs',{urls:['https://*']});
const result=[];
const publicPages=['home','pricing','contact','legal','register','login'];
let authenticated=false;
for (const [name,url] of Object.entries(routes)){
    if(!publicPages.includes(name)&&!authenticated){
        await visit('http://127.0.0.1:48752/qualification/login/1');authenticated=true;
    }
    for(const width of [360,390,768,1280,1920]){
        stage={name,width,errors:[],assets:[]};result.push(stage);
        await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false,screenWidth:width,screenHeight:900});
        await visit(url);
        Object.assign(stage,await evaluate(`new Promise(resolve => requestAnimationFrame(() => {
            const width=document.documentElement.clientWidth;
            const excess=Math.max(document.body.scrollWidth,document.documentElement.scrollWidth)-width;
            const clipped=[];
            if(excess>1)for(const node of document.body.querySelectorAll('*')){
                const rect=node.getBoundingClientRect();
                if(rect.right<=width+1||rect.width===0)continue;
                let parent=node.parentElement;
                let scrollable=false;
                while(parent&&parent!==document.body){if(['auto','hidden','scroll','clip'].includes(getComputedStyle(parent).overflowX)){scrollable=true;break;}parent=parent.parentElement;}
                if(!scrollable&&clipped.length<10)clipped.push({tag:node.tagName,id:node.id,cls:String(node.className).slice(0,160),right:Math.round(rect.right)});
            }
            resolve({innerWidth:window.innerWidth,excess,clipped,landmark:document.querySelector('h1,h2')?.innerText?.trim()??'',alpine:Boolean(window.Alpine),styles:document.styleSheets.length});
        }))`));
        if((name==='invoice_payments_credit_notes'||name==='reporting_period'||name==='billing')&&(width===360||width===1280)){
            const {data}=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
            fs.writeFileSync(folder+'/'+name+'-'+width+'.png',Buffer.from(data,'base64'));
        }
    }
}
stage=null;
await visit('http://127.0.0.1:48752/qualification/login/2');
for(const name of ['clients','quotes','invoices','purchases','dashboard']){
    stage={name:name+'_empty',width:390,errors:[],assets:[]};result.push(stage);
    await send('Emulation.setDeviceMetricsOverride',{width:390,height:900,deviceScaleFactor:1,mobile:false,screenWidth:390,screenHeight:900});
    await visit(routes[name]);
    Object.assign(stage,await evaluate('({excess:document.documentElement.scrollWidth-document.documentElement.clientWidth,landmark:document.querySelector("h1,h2")?.innerText?.trim()??""})'));
}
fs.writeFileSync(folder+'/browser-results.json',JSON.stringify(result,null,2));
const issues=result.filter(row=>row.status!==200||row.excess>1||row.errors.length||row.assets.length||!row.landmark);
console.log(JSON.stringify({runs:result.length,issues},null,2));
await send('Browser.close').catch(()=>{});
