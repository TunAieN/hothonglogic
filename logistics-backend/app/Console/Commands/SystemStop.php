<?php
namespace App\Console\Commands;
class SystemStop extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'system:stop {--open} {--no-browser}';
    protected $description = 'Drain and stop only the owned runtime, preserving MySQL3310 and Redis state.';
    protected string $runtimeAction = 'stop';
}
