import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const [mode,component,...options]=process.argv.slice(2);
if(!['serve','dev','dev:stop'].includes(mode)||!['admin','customer'].includes(component)||options.some(x=>x!=='--open')) {
  console.error('Usage: runtime-cli.mjs serve|dev admin|customer [--open]');process.exit(2);
}
if(mode==='dev'||mode==='dev:stop'){
 try{await (await import('./dev-vite.mjs')).development(component,mode==='dev:stop');}
 catch(error){console.error(error.stderr||error.message);process.exitCode=1;}
}else{
const python=path.join(process.env.LOCALAPPDATA||'','Programs','Python','Python312','python.exe');
if(!existsSync(python)){console.error('Existing runtime prerequisite Python3.12 missing; no software installed.');process.exit(2);}
const child=spawn(python,[path.join(root,'ops','runtime_cli.py'),mode==='serve'?'optimized':'dev','--component',component,...options],{stdio:'inherit',windowsHide:true,shell:false});
child.on('error',error=>{console.error('Runtime coordinator could not start: '+error.message);process.exitCode=2;});
child.on('exit',(code,signal)=>{process.exitCode=code??(signal?1:0);});
}
