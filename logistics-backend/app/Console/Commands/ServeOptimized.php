<?php
namespace App\Console\Commands;
class ServeOptimized extends \App\Console\RuntimeControlCommand
{
    protected $signature = 'serve:optimized {--open} {--no-browser}';
    protected $description = 'Ensure the shared optimized Apache runtime is ready (8000/5174/5173).';
    protected string $runtimeAction = 'optimized';
}
