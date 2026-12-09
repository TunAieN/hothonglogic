<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AiChatPrune extends Command
{
    protected $signature = 'ai-chat:prune';
    protected $description = 'Remove expired chatbot data only from isolated chatbot storage';
    public function handle(): int
    {
        $db = DB::connection('ai_chat');
        $count = $db->table('ai_conversations')->where('expires_at', '<=', now())->delete();
        $db->table('ai_tool_logs')->where('created_at', '<', now()->subDays(30))->delete();
        $this->info('Expired chatbot conversations removed: '.$count); return self::SUCCESS;
    }
}
