<?php
// Main/local persistence verification only. No bootstrap, FLUSH, reset or DB writes.
try {
 $p=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
 $qa=$p['scope']==='qa'&&$p['redis_port']===6382&&$p['db_port']===3311&&str_contains(str_replace('\\','/',$p['redis_data']),'/.codex-artifacts/');
 if(!$qa&&($p['scope']!=='main'||($p['usage_purpose']??'')!=='development_testing_demo'||$p['redis_port']!==6381))throw new RuntimeException('Profile scope');
 require $p['backend'].'/vendor/autoload.php';$path=$p['redis_settings_path'];$s=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
 if($s['operator']['port']!==$p['redis_port']||$s['operator']['host']!=='127.0.0.1')throw new RuntimeException('Redis identity');
 $r=new Predis\Client($s['operator']+['scheme'=>'tcp','timeout'=>0.5,'read_write_timeout'=>(($argv[2]??'')==='stop'?8:2)]);$info=$r->info();
 $mode=$argv[2]??'state';
 if($mode==='stop'){
  // The Python owner must first quiesce HTTP and verify process ownership.
  // A failed readiness check must not prevent an owned storage shutdown.
  try{$r->executeRaw(['SHUTDOWN','NOSAVE']);}catch(Predis\Connection\ConnectionException|Predis\TimeoutException $error){}
  $deadline=microtime(true)+5;
  do{$socket=@fsockopen('127.0.0.1',$p['redis_port'],$errno,$message,0.2);if(!is_resource($socket))exit;fclose($socket);usleep(100000);}while(microtime(true)<$deadline);
  throw new RuntimeException('Shutdown unconfirmed');
 }
 if($info['Persistence']['aof_enabled']!=='1'||$info['Persistence']['aof_last_write_status']!=='ok'||$info['Memory']['maxmemory_policy']!=='noeviction')throw new RuntimeException('AOF readiness');
 $h=hash_init('sha256');$counts=[];
 foreach(['limiter'=>'ledger','sessions'=>'registry'] as $kind=>$key){
  if(!str_starts_with($s[$kind]['namespace'],'main-local-demo-v2-'))throw new RuntimeException('Namespace identity');
  $prefix='vto:'.$s[$kind]['namespace'].':';if($r->get($prefix.'ready')!==$s[$kind]['epoch'])throw new RuntimeException('Epoch missing/changed');
  hash_update($h,$prefix.'ready|'.$r->get($prefix.'ready'));$key=$prefix.$key;$n=$r->hget($key,'@count');
  if(!is_string($n)||!ctype_digit($n)||(int)$n>=4500||$r->hlen($key)!==($kind==='limiter'?2*(int)$n+2:(int)$n+2)||$r->hget($key,'@format')!==($kind==='limiter'?'quota-hash-v2':'session-hash-v2'))throw new RuntimeException('Registry integrity/capacity');
  $counts[$kind]=(int)$n;$fields=$r->hkeys($key);sort($fields,SORT_STRING);
  foreach(array_chunk($fields,500) as $group){$values=$r->hmget($key,$group);foreach($group as $i=>$field)hash_update($h,$key.'|'.strlen($field).':'.$field.'|'.strlen($values[$i]).':'.$values[$i]);}
 }
 $out=['digest'=>hash_final($h),'counts'=>$counts,'run_id'=>$info['Server']['run_id'],'aof_write_status'=>$info['Persistence']['aof_last_write_status'],'aof_bytes'=>(int)$info['Persistence']['aof_current_size']];
 // Both checkpoints and recovery require an independent replay of the durable
 // AOF, including the accepted prefix. A stale checkpoint is not a reset target.
 $python=rtrim((string)getenv('LOCALAPPDATA'),'/\\').'/Programs/Python/Python312/python.exe';
 $process=proc_open([$python,__DIR__.'/aof_verify.py',$argv[1]],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
 if(!is_resource($process))throw new RuntimeException('AOF verifier unavailable');
 fwrite($pipes[0],json_encode($out));fclose($pipes[0]);$proof=stream_get_contents($pipes[1]);fclose($pipes[1]);$failure=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($process);
 if($exit!==0)throw new RuntimeException(trim($failure)?:'AOF verifier failed');
 $out['aof']=json_decode($proof,true,512,JSON_THROW_ON_ERROR);
 if($mode==='recover'){
  foreach(['limiter','sessions'] as $kind)$s[$kind]['run_id']=$out['run_id'];
  $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';file_put_contents($tmp,json_encode($s,JSON_PRETTY_PRINT));if(!rename($tmp,$path))throw new RuntimeException('Pin publication');
 }elseif($mode!=='state')throw new RuntimeException('Unsupported mode; bootstrap/reset forbidden');
 echo json_encode($out);
}catch(Throwable $e){
 if(isset($p['control'])&&is_dir($p['control'])){
  $message=$e->getMessage();foreach(['operator','limiter','sessions'] as $kind)if(!empty($s[$kind]['password']))$message=str_replace($s[$kind]['password'],'[REDACTED]',$message);
  file_put_contents($p['control'].'/store-error.json',json_encode(['type'=>get_class($e),'message'=>$message,'mode'=>$argv[2]??'state','time'=>date(DATE_ATOM)]));
 }
 fwrite(STDERR,"Main/local persistence verification failed; no reset performed; inspect private evidence\n");exit(2);
}
