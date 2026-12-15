<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
class DevCheck extends Command {
 protected $signature='dev:check {--json}';
 protected $description='List exact Development deltas, categories and scoped verification steps.';
 public function handle():int {
  $python=rtrim((string)getenv('LOCALAPPDATA'),'/\\').'/Programs/Python/Python312/python.exe';
  $args=[$python,dirname(base_path()).'/ops/dev_review.py','check'];if($this->option('json'))$args[]='--json';
  $p=new Process($args,dirname(base_path()));$p->setTimeout(60);return $p->run(fn($type,$text)=>$this->output->write($text));
 }
}
