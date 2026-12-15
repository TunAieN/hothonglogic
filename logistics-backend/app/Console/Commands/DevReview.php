<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
class DevReview extends Command {
 protected $signature='dev:review {module : Scoped verifier, finance, chatbot or security} {--scope= : Required approved scope for security}';
 protected $description='Run scoped QA3311 and accept exact Development delta only after PASS.';
 public function handle():int {
  $python=rtrim((string)getenv('LOCALAPPDATA'),'/\\').'/Programs/Python/Python312/python.exe';
  $args=[$python,dirname(base_path()).'/ops/dev_review.py','review',$this->argument('module')];
  if($this->option('scope')!==null){$args[]='--scope';$args[]=$this->option('scope');}
  $p=new Process($args,dirname(base_path()));
  $p->setTimeout(300);return $p->run(fn($type,$text)=>$this->output->write($text));
 }
}
