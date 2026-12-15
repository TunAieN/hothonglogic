<?php
// Runtime-owned safety gate; never changes application/business routing.
if(PHP_SAPI==='cli')return; // Artisan commands have no HTTP peer; cli-server still passes the HTTP gate.
$script=realpath($_SERVER['SCRIPT_FILENAME']??'');$uploads=realpath($runtime.'/public/storage');
if($script&&$uploads&&str_starts_with(strtolower(str_replace('\\','/',$script)),rtrim(strtolower(str_replace('\\','/',$uploads)),'/').'/')){http_response_code(403);exit;}
$deny=static function(string $reason):never{http_response_code(503);header('Content-Type: application/json');header('Retry-After: 2');header('Cache-Control: no-store');echo json_encode(['code'=>'RUNTIME_ADMISSION_PAUSED','reason'=>$reason]);exit;};
$remote=$_SERVER['REMOTE_ADDR']??'';if($remote!=='::1'&&!preg_match('/\A127\.(?:[0-9]{1,3}\.){2}[0-9]{1,3}\z/D',$remote))$deny('loopback_only');
$deadline=microtime(true)+3;
do{
 clearstatcache();$state=json_decode(@file_get_contents($runtime.'/supervisor.json')?:'{}',true);
 if(empty($state['admissions'])||abs(time()-(int)($state['epoch_seconds']??0))>10||is_file($runtime.'/pause')||is_file($runtime.'/stop'))$deny('supervisor_not_ready');
 $lock=fopen($runtime.'/admission.lock','c');if(!$lock||!flock($lock,LOCK_EX))$deny('admission_lock');
 $state=json_decode(@file_get_contents($runtime.'/supervisor.json')?:'{}',true);
 if(empty($state['admissions'])||abs(time()-(int)($state['epoch_seconds']??0))>10||is_file($runtime.'/pause')||is_file($runtime.'/stop')){flock($lock,LOCK_UN);fclose($lock);$deny('supervisor_not_ready');}
 // The initial commissioned workload remains five concurrent admitted requests.
 if(count(glob($runtime.'/active/*.json')?:[])<5){$marker=$runtime.'/active/'.getmypid().'-'.bin2hex(random_bytes(12)).'.json';if(file_put_contents($marker,json_encode(['pid'=>getmypid(),'start'=>microtime(true)]))===false){flock($lock,LOCK_UN);fclose($lock);$deny('marker_write_failed');}register_shutdown_function(static function()use($marker){if(is_file($marker))unlink($marker);});flock($lock,LOCK_UN);fclose($lock);return;}
 flock($lock,LOCK_UN);fclose($lock);usleep(20000);
}while(microtime(true)<$deadline);
$deny('five_concurrent_requests');
