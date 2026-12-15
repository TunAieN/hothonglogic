<?php
namespace App\Console\Commands;
class SystemStart extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'system:start {--open} {--no-browser}';
    protected $description = 'Start or reuse the enrolled shared runtime; preserve the active mode.';
    protected string $runtimeAction = 'start';
}
