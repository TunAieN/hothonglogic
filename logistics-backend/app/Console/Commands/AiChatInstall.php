<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AiChatInstall extends Command
{
    protected $signature = 'ai-chat:install';
    protected $description = 'Install isolated chatbot SQLite schema without changing operational MySQL';
    public function handle(): int
    {
        $path = storage_path(app()->environment('testing') ? 'app/ai-chat-qa.sqlite' : 'app/ai-chat.sqlite');
        if (config('database.connections.ai_chat.driver') !== 'sqlite' || config('database.connections.ai_chat.database') !== $path) {
            $this->error('Refusing unexpected chatbot database target.'); return self::FAILURE;
        }
        if (! is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        if (! file_exists($path)) touch($path);
        $this->info('Chatbot SQLite: '.$path.'; operational MySQL unchanged.');
        return $this->call('migrate', ['--database' => 'ai_chat', '--path' => 'database/chat-migrations', '--force' => true]);
    }
}
