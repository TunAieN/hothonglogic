<?php
// Existing QA config only; no app bootstrap, migration, credentials in output.
try{
 $p=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
 if($p['scope']!=='qa'||$p['db_port']!==3311||$p['db_name']!=='logistics_system_test')throw new RuntimeException('QA identity');
 require $p['backend'].'/vendor/autoload.php';$c=require $p['runtime'].'/config.php';$d=$c['database']['connections']['mysql'];
 if((int)$d['port']!==3311||$d['database']!=='logistics_system_test')throw new RuntimeException('QA config');
 $db=new PDO('mysql:host=127.0.0.1;port=3311;dbname=logistics_system_test',$d['username'],$d['password'],[PDO::ATTR_TIMEOUT=>2]);
 $row=$db->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
 if($row['db']!=='logistics_system_test'||(int)$row['port']!==3311)throw new RuntimeException('Physical QA identity');
 $env=Dotenv\Dotenv::parse(file_get_contents($p['backend'].'/.env.testing'));
 if(($env['DB_PORT']??'')!=='3311'||($env['DB_DATABASE']??'')!=='logistics_system_test'||($env['DB_USERNAME']??'')!=='viettrung_qa_runner')throw new RuntimeException('QA test environment');
 // Captured in memory by the runner; never written into logs or shown to users.
 echo ($argv[2]??'')==='--environment'?json_encode($env,JSON_THROW_ON_ERROR):'QA3311 verified';
}catch(Throwable $e){fwrite(STDERR,'QA3311 readiness failed; no test or baseline update performed');exit(1);}
