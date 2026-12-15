<?php
namespace App\Console\Commands;
class DevServer extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'dev:server {--open} {--no-browser}';
    protected $description = 'Start only the Development Apache backend8000 and its existing Redis dependency.';
    protected string $runtimeAction = 'backend-dev';
}
