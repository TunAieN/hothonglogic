<?php
namespace App\Console\Commands;
class SystemRestart extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'system:restart {--open} {--no-browser}';
    protected $description = 'Restart the current owned engine through the existing coordinator.';
    protected string $runtimeAction = 'restart';
}
