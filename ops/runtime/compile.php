<?php
// Writes only this profile's private config/schema cache. No migrations or business calls.
$p=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$b=$p['backend'];$v=$p['runtime'];$qa=$p['scope']==='qa';
$dev=in_array('--development-backend',$argv,true);if($dev&&!$qa&&($p['http_mode']??'')!=='development')throw new RuntimeException('Development cache requires the enrolled Development profile');
if(PHP_SAPI!=='cli'||!in_array($p['scope'],['qa','main'],true))throw new RuntimeException('Owned CLI QA/main profile required');
if($qa&&($p['db_port']!==3311||$p['db_name']!=='logistics_system_test'||$p['db_user']!=='viettrung_qa_runner'))throw new RuntimeException('Physical QA configuration gate');
require $b.'/vendor/autoload.php';
if(!$qa){
 require_once __DIR__.'/authorization.php';$approval=vtoAuthorizeMain($p,$argv[1]);
 if(!version_compare(Composer\InstalledVersions::getVersion('laravel/framework'),'12.77.0','>='))throw new RuntimeException('Approved framework security resolution12.77.0 is required before main activation');
 if($p['db_port']!==3310||$p['db_name']!=='logistics_system'||empty($p['source_env_path'])||!hash_equals($p['source_env_sha256'],hash_file('sha256',$p['source_env_path'])))throw new RuntimeException('Main database/source environment manifest gate');
 if(!is_file($p['redis_settings_path'])||empty($p['business_storage_path'])||!is_dir($p['business_storage_path']))throw new RuntimeException('Licensed Redis and preserved business payload prerequisites missing');
 // This CLI process only: use the exact unchanged operating .env, never QA credentials/flags.
 Dotenv\Dotenv::createUnsafeMutable(dirname($p['source_env_path']),basename($p['source_env_path']))->load();
}
foreach(['storage/logs','storage/app/public','storage/framework/sessions','storage/framework/cache/data','storage/framework/views']as$path)if(!is_dir($v.'/'.$path))mkdir($v.'/'.$path,0700,true);
$env=['APP_ENV'=>$qa?'testing':($dev?(string)env('APP_ENV','production'):'production'),'APP_DEBUG'=>'false','APP_CONFIG_CACHE'=>$p['cache_relative'].'/absent.php','APP_SERVICES_CACHE'=>$p['cache_relative'].'/services.php','APP_PACKAGES_CACHE'=>$p['cache_relative'].'/packages.php','APP_EVENTS_CACHE'=>$p['cache_relative'].'/events.php','LARAVEL_STORAGE_PATH'=>$v.'/storage','VIEW_COMPILED_PATH'=>$v.'/storage/framework/views','DB_CONNECTION'=>'mysql','DB_PORT'=>(string)$p['db_port'],'DB_DATABASE'=>$p['db_name'],'DB_HOST'=>'127.0.0.1','DB_USERNAME'=>$p['db_user']];
if($qa)$env+=['MAIL_MAILER'=>'array','SEPAY_ENABLED'=>'false','SEPAY_WEBHOOK_ENABLED'=>'false','GHN_MODE'=>'preview','AI_CHAT_ENABLED'=>'false','AI_CHAT_PUBLIC_ENABLED'=>'false'];foreach($env as$k=>$val){putenv($k.'='.$val);$_ENV[$k]=$_SERVER[$k]=$val;}
$app=require $b.'/bootstrap/app.php';if($qa){if(!empty($p['qa_env_path'])){if(!is_file($p['qa_env_path']))throw new RuntimeException('Private QA environment missing');$app->useEnvironmentPath(dirname($p['qa_env_path']));$app->loadEnvironmentFrom(basename($p['qa_env_path']));}else{$app->loadEnvironmentFrom('.env.testing');}}else{$app->useEnvironmentPath(dirname($p['source_env_path']));$app->loadEnvironmentFrom(basename($p['source_env_path']));}$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$id=Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() db,@@port port,CURRENT_USER() account');if($id->db!==$p['db_name']||(int)$id->port!==$p['db_port']||$id->account!==$p['db_user'].'@127.0.0.1')throw new RuntimeException('Physical database identity failed');
$s=json_decode(file_get_contents($p['redis_settings_path']),true,512,JSON_THROW_ON_ERROR);
config(['app.debug'=>false,'cache.default'=>'file','session.driver'=>'file','session.cookie'=>$p['session_cookie'],'session.files'=>$v.'/storage/framework/sessions','view.compiled'=>$v.'/storage/framework/views',
 'lighthouse.schema_cache.enable'=>true,'lighthouse.schema_cache.path'=>$v.'/schema-cache.php','rate_limiting.enabled'=>true,'rate_limiting.graphql_actor_policy'=>true,'rate_limiting.graphql_aggregate_ip_limit'=>600,'rate_limiting.graphql_preauth_ip_limit'=>1200,
 'security_redis.limiter'=>$s['limiter'],'security_redis.sessions'=>$s['sessions'],'security_redis.session_protection'=>true]);
if($qa)config(['database.test_database_name'=>'logistics_system_test','database.test_database_host'=>'127.0.0.1','database.test_database_port'=>3311,'database.test_database_username'=>'viettrung_qa_runner','app.url'=>'http://127.0.0.1:'.$p['ports']['backend'],'session.domain'=>null,'session.secure'=>false,'business.writes_enabled'=>true,'business.financial_writes_enabled'=>true,'sepay.enabled'=>false,'sepay.webhook_enabled'=>false,'services.ghn.mode'=>'preview','services.ghn.base_url'=>'http://127.0.0.1:9','services.ghn.token'=>'','mail.default'=>'array','queue.default'=>'sync','cors.allowed_origins'=>['http://127.0.0.1:'.$p['ports']['admin'],'http://127.0.0.1:'.$p['ports']['customer']]]);
// Main keeps every original business/provider flag, APP_KEY, auth/hash/CORS/cookie policy.
$payload=$p['business_storage_path']??($v.'/storage/app');$public=$v.'/public';if(!is_dir($public))mkdir($public,0700,true);if(!is_dir($payload.'/public'))mkdir($payload.'/public',0700,true);
if($p['scope']==='qa'&&!str_contains(str_replace('\\','/',$payload),'/.codex-artifacts/'))throw new RuntimeException('QA payload storage must remain in isolated artifacts');
$oldRoot=str_replace('\\','/',$v.'/storage/app');foreach(config('filesystems.disks')as$name=>$disk){$root=str_replace('\\','/',$disk['root']??'');if(($disk['driver']??null)==='local'&&($root===$oldRoot||str_starts_with($root,$oldRoot.'/')))config(['filesystems.disks.'.$name.'.root'=>$payload.substr($root,strlen($oldRoot))]);}
$chat=$qa?$payload.'/ai-chat-qa.sqlite':($p['ai_database_path']??$payload.'/ai-chat.sqlite');if(!$qa&&config('ai_chat.enabled')&&!is_file($chat))throw new RuntimeException('Existing chatbot SQLite database required; never initialize a blank replacement');
require_once __DIR__.'/RuntimePathsProvider.php';
config(['runtime_paths.public'=>$public,'database.connections.ai_chat.database'=>$chat,'app.providers'=>[...config('app.providers'),VtoRuntime\RuntimePathsProvider::class]]);$app->usePublicPath($public);$prelude='require_once '.var_export(__DIR__.'/RuntimePathsProvider.php',true).'; ';
if(isset($p['qa_trace_provider'])){
 if($p['scope']!=='qa'||!is_file($p['qa_trace_provider']))throw new RuntimeException('QA-only trace provider gate');
 $hold=$v.'/session-hold';if(!is_dir($hold))mkdir($hold,0700,true);
 require_once $p['qa_trace_provider'];
 config(['app.providers'=>[...config('app.providers'),ReadinessQa\TraceProvider::class],'qa.session_hold_root'=>$hold,'qa.session_hold_nonce'=>$p['qa_trace_nonce']]);$prelude.='require_once '.var_export($p['qa_trace_provider'],true).'; ';
}
// Warm the final effective provider list (including package discovery) before
// admissions/Apache start. Otherwise the first parallel HTTP requests all try
// to replace services.php on Windows after the runtime provider was appended.
$app->registerConfiguredProviders();
$c=$app['config']->all();file_put_contents($v.'/config.php','<?php '.$prelude.'return '.var_export($c,true).';');$kernel=$app->make(Illuminate\Contracts\Console\Kernel::class);$exit=$kernel->call('lighthouse:cache');if($exit!==0||!is_file($v.'/schema-cache.php'))throw new RuntimeException('Schema cache build failed');
echo $qa?'QA full business flags ON; providers/financial external effects OFF; config and schema compiled':'Owner-authorized main config compiled from unchanged operating .env; original business/provider policy preserved';
