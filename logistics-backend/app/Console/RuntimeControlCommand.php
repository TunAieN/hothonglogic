<?php

namespace App\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** Console-only adapter. It never starts PHP/Vite/Apache directly. */
abstract class RuntimeControlCommand extends Command
{
    protected string $runtimeAction;

    public function handle(): int
    {
        if ($this->option('open') && $this->option('no-browser')) {
            $this->error('Choose --open or --no-browser, not both.');
            return self::INVALID;
        }
        $python = rtrim((string) getenv('LOCALAPPDATA'), '/\\').'/Programs/Python/Python312/python.exe';
        $adapter = dirname(base_path()).'/ops/runtime_cli.py';
        if (! is_file($python) || ! is_file($adapter)) {
            $this->error('Existing runtime prerequisite/adapter missing. No software installed.');
            return self::FAILURE;
        }
        $args = [$python, $adapter, $this->runtimeAction, '--component', $this->runtimeAction === 'optimized' ? 'backend' : 'system'];
        if ($this->option('open')) $args[] = '--open';
        $process = new Process($args, dirname(base_path()));
        $process->setTimeout(null); // Coordinator owns bounded readiness/drain deadlines.
        return $process->run(function ($type, $buffer): void {
            $this->output->write($buffer);
        });
    }
}
