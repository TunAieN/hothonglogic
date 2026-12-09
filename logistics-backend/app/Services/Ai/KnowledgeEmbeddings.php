<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class KnowledgeEmbeddings
{
    public function embed(array $texts, bool $query = false): array
    {
        $model = config('ai_chat.embedding_model');
        if (! preg_match('/^[a-zA-Z0-9._-]+$/', $model)) throw new RuntimeException('Invalid embedding model');
        $response = Http::withHeaders(['x-goog-api-key' => config('ai_chat.key')])->connectTimeout(5)->timeout(15)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':batchEmbedContents', [
                'requests' => array_map(fn ($text) => ['model' => 'models/'.$model, 'content' => ['parts' => [['text' => $text]]], 'taskType' => $query ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT', 'outputDimensionality' => 768], $texts),
            ]);
        $vectors = $response->json('embeddings');
        if (! $response->successful() || ! is_array($vectors) || count($vectors) !== count($texts)) throw new RuntimeException('Embedding unavailable');
        return array_map(fn ($entry) => $entry['values'], $vectors);
    }

    public function cosine(array $a, array $b): float
    {
        if (count($a) !== count($b) || ! $a) return 0;
        $dot = $aa = $bb = 0;
        foreach ($a as $i => $value) { $dot += $value * $b[$i]; $aa += $value * $value; $bb += $b[$i] * $b[$i]; }
        return $aa && $bb ? $dot / sqrt($aa * $bb) : 0;
    }
}
