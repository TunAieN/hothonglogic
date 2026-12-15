<?php
// OFFLINE deterministic conversion only. Does not connect, reset, expire or delete Redis.
// The operator must drain old writers and export a coherent, signed/hash-bound snapshot
// before this file is used. Publishing/activating converted namespaces is a separate gate.
try{
 $input=$argv[1]??'';$output=$argv[2]??'';if(!$input||!$output||file_exists($output))throw new RuntimeException('New output path required');$raw=file_get_contents($input);$x=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
 if(($x['format']??'')!=='vto-redis-v1-drained-export'||($x['quiescent']??false)!==true||empty($x['source_run_id'])||empty($x['limiter_epoch'])||empty($x['session_epoch']))throw new RuntimeException('Drained export identity missing');
 $index=$x['index']??null;$budgets=$x['budgets']??null;$registry=$x['registry']??null;if(!is_array($index)||!is_array($budgets)||!is_array($registry)||count($index)>50000||count($registry)>50000)throw new RuntimeException('Snapshot structure/capacity');
 $keys=array_keys($index);$actual=array_keys($budgets);sort($keys);sort($actual);if($keys!==$actual)throw new RuntimeException('Known budget loss/unindexed state');
 $ledger=['@format'=>'quota-hash-v2','@count'=>(string)count($index)];
 foreach($index as$key=>$member){if($member!==true||!preg_match('/\Avto:[a-zA-Z0-9_-]{8,80}:budget:([a-f0-9]{64})\z/D',$key,$m))throw new RuntimeException('Budget index invalid');$s=$budgets[$key];
  if(!is_array($s)||($s['v']??null)!==1||!is_int($s['used']??null)||$s['used']<0||$s['used']>1000000||!is_int($s['expires']??null)||!is_int($s['seconds']??null)||$s['seconds']<1||$s['seconds']>86400||!is_array($s['pending']??null))throw new RuntimeException('Budget state corrupt');
  if(count($s['pending'])>$s['used'])throw new RuntimeException('Pending count corrupt');foreach($s['pending']as$ticket=>$v)if(!preg_match('/\A[a-f0-9]{32}\z/D',$ticket)||$v!==true)throw new RuntimeException('Pending ticket invalid');
  // Preserve expired state as well: cleanup/reset must follow the normal Lua lifecycle.
  $s['pending']=(object)$s['pending'];$ledger['b:'.$m[1]]=json_encode($s,JSON_THROW_ON_ERROR);$ledger['i:'.$m[1]]='1';
 }
 $sessions=['@format'=>'session-hash-v2','@count'=>(string)count($registry)];$tombs=0;
 foreach($registry as$digest=>$s){if(!preg_match('/\A[a-f0-9]{64}\z/D',$digest))throw new RuntimeException('Session digest invalid');if($s==='revoked'){$sessions['s:'.$digest]='r';$tombs++;continue;}
  if(!is_array($s)||!preg_match('/\A[a-f0-9]{64}\z/D',$s['root']??'')||!is_int($s['expires']??null)||$s['expires']<1||!array_key_exists($s['root'],$registry))throw new RuntimeException('Session root/expiry invalid');$root=$registry[$s['root']];if($root!=='revoked'&&(!is_array($root)||($root['root']??'')!==$s['root']))throw new RuntimeException('Session family invalid');$sessions['s:'.$digest]='a|'.$s['root'].'|'.$s['expires'];
 }
 $result=['format'=>'vto-redis-v2-unpublished-plan','source_sha256'=>hash('sha256',$raw),'source_run_id'=>$x['source_run_id'],'source_epochs'=>[$x['limiter_epoch'],$x['session_epoch']],'limiter_count'=>count($index),'session_count'=>count($registry),'tombstones'=>$tombs,'ledger'=>$ledger,'registry'=>$sessions,'readiness_published'=>false,'old_state_deleted'=>false];$bytes=json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);if(file_put_contents($output,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('Plan output failed');echo json_encode(['pass'=>true,'source_sha256'=>$result['source_sha256'],'output_sha256'=>hash('sha256',$bytes),'counts'=>[count($index),count($registry)],'preserved_tombstones'=>$tombs,'published'=>false]);
}catch(Throwable $e){fwrite(STDERR,'Offline conversion rejected: '.$e->getMessage().PHP_EOL);exit(2);}
