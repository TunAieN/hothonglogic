<?php

namespace App\Console\Commands;

use App\Services\Ai\KnowledgeEmbeddings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class AiChatIndex extends Command
{
    protected $signature = 'ai-chat:reindex {--keyword-only : Import published public documents without a provider call}';
    protected $description = 'Import explicit public knowledge allowlist and optionally build semantic vectors';
    public function handle(KnowledgeEmbeddings $embeddings): int
    {
        $docs = json_decode(file_get_contents(resource_path('ai/knowledge.json')), true, 512, JSON_THROW_ON_ERROR);
        $docs = array_values(array_filter($docs, fn ($d) => $d['publication_status'] === 'published' && $d['visibility'] === 'public' && hash_equals($d['content_hash'], hash('sha256', $d['content']))));
        $vectors = [];
        if (! $this->option('keyword-only')) {
            try { $vectors = $embeddings->embed(array_map(fn ($d) => $d['title']."\n".$d['content'], $docs)); }
            catch (Throwable) { $this->warn('Semantic provider unavailable; importing keyword fallback. No raw provider data logged.'); }
        }
        $db = DB::connection('ai_chat');
        $db->transaction(function () use ($db, $docs, $vectors) {
            $db->table('ai_knowledge_documents')->whereNotIn('document_id', array_column($docs, 'document_id'))->delete();
            foreach ($docs as $i => $doc) {
                $db->table('ai_knowledge_documents')->updateOrInsert(['document_id' => $doc['document_id']], ['content_hash' => $doc['content_hash'], 'metadata' => json_encode($doc + ['embedding_model' => config('ai_chat.embedding_model')], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                $db->table('ai_knowledge_chunks')->where('document_id', $doc['document_id'])->delete();
                $db->table('ai_knowledge_chunks')->insert(['document_id' => $doc['document_id'], 'content' => $doc['content'], 'embedding' => isset($vectors[$i]) ? json_encode($vectors[$i]) : null]);
            }
        });
        $this->info('Indexed '.count($docs).' public chunks; semantic vectors: '.count($vectors));
        return $vectors || $this->option('keyword-only') ? self::SUCCESS : self::FAILURE;
    }
}
