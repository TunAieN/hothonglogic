export class EvidenceXhr {
 static instances:EvidenceXhr[]=[]; static fail=false;
 upload:{onprogress?: (e:{lengthComputable:boolean;loaded:number;total:number})=>void}={};status=201;responseText='';onload?:()=>void;onerror?:()=>void;url='';body?:FormData;
 open(_method:string,url:string){this.url=url;EvidenceXhr.instances.push(this);}
 setRequestHeader(){}
 send(body:FormData){this.body=body;queueMicrotask(()=>{this.upload.onprogress?.({lengthComputable:true,loaded:65,total:100});this.status=EvidenceXhr.fail?503:201;this.responseText=JSON.stringify(EvidenceXhr.fail?{message:'QA upload failed'}:{attachments:[{id:90,name:'inspection.png',mime:'image/png',size:4,internal:true,uploaded_by:'QA',created_at:'2026-12-07'}]});this.onload?.();});}
}
