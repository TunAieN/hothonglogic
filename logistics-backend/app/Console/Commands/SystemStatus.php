<?php
namespace App\Console\Commands;
class SystemStatus extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'system:status {--open} {--no-browser}';
    protected $description = 'Report verified runtime health, or STOPPED without starting any process.';
    protected string $runtimeAction = 'status';
}
