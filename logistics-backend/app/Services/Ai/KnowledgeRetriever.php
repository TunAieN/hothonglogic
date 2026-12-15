<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class KnowledgeRetriever
{
    public function retrieve(string $query, ?array $documents = null): array
    {
        $semantic = [];
        if ($documents === null && config('ai_chat.semantic_enabled')) {
            try {
                $indexed = DB::connection('ai_chat')->table('ai_knowledge_chunks as c')->join('ai_knowledge_documents as d', 'c.document_id', '=', 'd.document_id')->whereNotNull('c.embedding')->get(['c.document_id', 'c.embedding', 'd.content_hash', 'd.metadata']);
                if ($indexed->isNotEmpty()) {
                    $embeddings = app(KnowledgeEmbeddings::class);
                    $vector = $embeddings->embed([$query], true)[0];
                    foreach ($indexed as $entry) {
                        if ((json_decode($entry->metadata, true)['embedding_model'] ?? '') !== config('ai_chat.embedding_model')) {
                            continue;
                        }
                        $semantic[$entry->document_id] = ['hash' => $entry->content_hash, 'score' => $embeddings->cosine($vector, json_decode($entry->embedding, true))];
                    }
                }
            } catch (Throwable) { /* Bounded keyword fallback if embeddings or index are unavailable. */
            }
        }
        $documents ??= json_decode(file_get_contents(resource_path('ai/knowledge.json')), true, 512, JSON_THROW_ON_ERROR);
        $tokens = $this->tokens($query);
        $now = now();
        $matches = [];
        foreach ($documents as $document) {
            if (! $this->approved($document)) {
                continue;
            }
            $words = $this->tokens($document['title'].' '.$document['category'].' '.$document['content']);
            $score = count(array_intersect($tokens, $words)) / max(1, count($tokens));
            if (isset($semantic[$document['document_id']]) && hash_equals($document['content_hash'], $semantic[$document['document_id']]['hash'])) {
                $score = 0.35 * $score + 0.65 * max(0, $semantic[$document['document_id']]['score']);
            }
            if ($score > 0) {
                $matches[] = $document + ['score' => $score];
            }
        }
        usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($matches, 0, 4);
    }

    private function tokens(string $text): array
    {
        return array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($text))), fn ($word) => strlen($word) > 1 && ! in_array($word, ['toi', 'cua', 'cho', 'nhung', 'cac', 'nao', 'the', 'nay', 'mot', 'voi', 'ban', 'duoc'], true))));
    }

    public function approved(array $document): bool
    {
        try {
            return ($document['publication_status'] ?? '') === 'published' && ($document['visibility'] ?? '') === 'public'
                && ! empty($document['last_verified_at']) && ! empty($document['content_hash'])
                && (! ($document['effective_from'] ?? null) || now()->gte($document['effective_from']))
                && (! ($document['effective_to'] ?? null) || now()->lt($document['effective_to']))
                && hash_equals($document['content_hash'], hash('sha256', $document['content']))
                && (! isset($document['summary']) || (! empty($document['summary_hash']) && hash_equals($document['summary_hash'], hash('sha256', $document['summary']))));
        } catch (Throwable) {
            return false;
        }
    }
}
