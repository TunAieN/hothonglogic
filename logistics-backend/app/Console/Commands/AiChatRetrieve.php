<?php

namespace App\Console\Commands;

use App\Services\Ai\KnowledgeRetriever;
use Illuminate\Console\Command;

class AiChatRetrieve extends Command
{
    protected $signature = 'ai-chat:retrieve {query}';
    protected $description = 'Inspect retrieved public source IDs and scores without calling the chat model';
    public function handle(KnowledgeRetriever $retriever): int
    {
        foreach ($retriever->retrieve($this->argument('query')) as $row) $this->line($row['document_id'].' '.round($row['score'], 4));
        return self::SUCCESS;
    }
}
