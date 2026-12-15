<?php
// Parse only; never require/execute application source or bootstrap a database.
require dirname(__DIR__).'/logistics-backend/vendor/autoload.php';$errors=[];
foreach(json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR) as $file){
 try{
  $code=file_get_contents($file);
  if(str_ends_with($file,'.graphql')){
   if(trim(preg_replace('/^\s*#.*$/m','',$code))!=='')GraphQL\Language\Parser::parse($code);
  }else token_get_all($code,TOKEN_PARSE);
 }catch(ParseError|GraphQL\Error\SyntaxError $e){$errors[]=['file'=>$file,'line'=>method_exists($e,'getLocations')?($e->getLocations()[0]->line??null):$e->getLine(),'error'=>$e->getMessage()];}
}
echo json_encode($errors,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
exit($errors?1:0);
