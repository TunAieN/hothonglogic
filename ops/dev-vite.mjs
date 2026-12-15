import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {existsSync,readFileSync} from 'node:fs';
import path from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';
const run=promisify(execFile),root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
export async function development(component,stopOnly=false){
 const python=path.join(process.env.LOCALAPPDATA||'','Programs/Python/Python312/python.exe');
 const helper=path.join(root,'ops/dev_components.py');
 if(stopOnly){const x=await run(python,[helper,'stop',component],{windowsHide:true});process.stdout.write(x.stdout);return;}
 const x=await run(python,[helper,'reserve',component,'--pid',String(process.pid)],{windowsHide:true});const {claim,stop_file,backend_port,admin_port}=JSON.parse(x.stdout);
 let server,closing=false,stopTimer,apiTimer;
 async function close(){
  if(closing)return;closing=true;clearInterval(stopTimer);clearInterval(apiTimer);
  try{await server?.close();await run(python,[helper,'release',component,'--pid',String(process.pid)],{windowsHide:true});}catch(e){console.error('Vite ownership cleanup: '+(e.stderr||e.message));}
  process.exitCode=0;
 }
 try{
  const folder=component==='admin'?'admin-panel':'customer-web',source=path.join(root,folder);
  process.env.VITE_API_BASE_URL='http://127.0.0.1:'+admin_port;process.env.VITE_CUSTOMER_API_URL='';
  const {createServer,loadConfigFromFile,mergeConfig}=await import(pathToFileURL(path.join(source,'node_modules/vite/dist/node/index.js')).href);
  const original=await loadConfigFromFile({command:'serve',mode:'development'},path.join(source,component==='admin'?'vite.config.ts':'vite.config.js'));
  const target='http://127.0.0.1:'+backend_port,proxy={};
  for(const url of ['/customer-portal/chat/messages','/customer-portal/public-chat/messages'])proxy[url]={target,proxyTimeout:120000};
  for(const url of ['/graphql','/api','/customer-auth','/customer-portal','/sanctum','/storage'])proxy[url]=target;
  const config=mergeConfig(original.config,{root:source,configFile:false,server:{host:'127.0.0.1',port:claim.port,strictPort:true,proxy}});
  // Managed endpoints must retain the selected backend (also in isolated QA).
  // Put chatbot-specific timeouts before the generic customer-portal route.
  config.server.proxy={...proxy,...Object.fromEntries(Object.entries(config.server.proxy).filter(([key])=>!(key in proxy)))};
  server=await createServer(config);await server.listen();server.printUrls();
  console.log(`${component} Vite only. Ctrl+C or npm run dev:stop stops only this frontend.`);
  let connected;
  async function checkApi(){
   let ok=false;try{const r=await fetch(target+'/__runtime_health/',{signal:AbortSignal.timeout(1000)});ok=r.ok&&(await r.json()).supervisor?.admissions===true;}catch{}
   if(ok!==connected){connected=ok;console.log(ok?'API connected: '+target:'API chưa kết nối tại '+target+'. Vite vẫn chạy; khởi động backend riêng bằng php artisan dev:server.');}
  }
  await checkApi();apiTimer=setInterval(checkApi,5000);
  stopTimer=setInterval(()=>{if(existsSync(stop_file)&&readFileSync(stop_file,'utf8')===claim.token)void close();},500);
  for(const signal of ['SIGINT','SIGTERM','SIGBREAK'])process.on(signal,()=>void close());
 }catch(error){await close();throw error;}
}
