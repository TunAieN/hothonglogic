<?php
namespace App\Console\Commands;
class DevStop extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'dev:stop {--open} {--no-browser}';
    protected $description = 'Drain only the Development backend and owned Redis; leave independent Vite terminals running.';
    protected string $runtimeAction = 'backend-stop';
}
