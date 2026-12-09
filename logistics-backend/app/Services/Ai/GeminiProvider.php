<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GeminiProvider
{
    public function generate(array $contents, string $system, array $declarations, string $correlationId, ?string $preferredModel = null, array $requiredTools = [], ?float $deadline = null): array
    {
        if (! config('ai_chat.key')) throw new RuntimeException('AI_NOT_CONFIGURED');
        $models = array_values(array_unique(array_filter([config('ai_chat.model'), config('ai_chat.fallback_model')])));
        if ($preferredModel !== null) $models = array_values(array_filter($models, fn ($model) => $model === $preferredModel));
        foreach ($models as $index => $model) {
            if (! preg_match('/^[a-zA-Z0-9._-]+$/', $model)) throw new RuntimeException('AI_MODEL_INVALID');
            $circuit = app(ProviderCircuit::class);
            if (! $circuit->available($model)) {
                Log::info('ai_chat.circuit_skip', ['correlation_id' => $correlationId, 'model' => $model]);
                continue;
            }
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $remaining = $deadline === null ? 45 : $deadline - microtime(true);
                if ($remaining <= 0) throw new RuntimeException('AI_TIMEOUT');
                $started = microtime(true);
                try {
                    $response = Http::withHeaders(['x-goog-api-key' => config('ai_chat.key')])
                        ->connectTimeout(min(5, $remaining))->timeout(min($remaining, max(1, min(45, config('ai_chat.timeout')))))
                        ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent', [
                            'systemInstruction' => ['parts' => [['text' => $system]]],
                            'contents' => $contents,
                            'tools' => [['functionDeclarations' => $declarations]],
                            'generationConfig' => ['maxOutputTokens' => config('ai_chat.max_output_tokens'), 'temperature' => 0.2],
                        ] + ($requiredTools ? ['toolConfig' => ['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => $requiredTools]]] : []));
                    Log::info('ai_chat.provider', ['correlation_id' => $correlationId, 'model' => $model,
                        'fallback' => $model !== config('ai_chat.model'), 'status' => $response->status(), 'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                        'usage' => array_intersect_key($response->json('usageMetadata') ?? [], array_flip(['promptTokenCount', 'candidatesTokenCount', 'totalTokenCount']))]);
                    if ($response->successful()) {
                        $circuit->succeeded($model);
                        $content = $response->json('candidates.0.content');
                        if (! is_array($content) || empty($content['parts'])) throw new RuntimeException('AI_EMPTY_RESPONSE');
                        return ['content' => $content, 'model' => $model, 'fallback' => $model !== config('ai_chat.model')];
                    }
                    // Auth, malformed requests and invalid models must remain visible to operators; never hide them with fallback.
                    if (! in_array($response->status(), [429, 500, 502, 503, 504], true)) throw new RuntimeException('AI_PROVIDER_REJECTED');
                    if ($response->status() === 429) {
                        $metadata = $circuit->quotaMetadata($response);
                        $circuit->open($model, $metadata['retry_seconds']);
                        Log::warning('ai_chat.quota', ['correlation_id' => $correlationId, 'model' => $model] + $metadata);
                        break; // RetryInfo can be hours: use only the configured fallback, do not hammer this model.
                    }
                    $circuit->failed($model);
                } catch (ConnectionException) {
                    Log::warning('ai_chat.connection', ['correlation_id' => $correlationId, 'model' => $model]);
                    $circuit->failed($model);
                    break; // A timeout already consumed the per-model budget; move to the configured fallback.
                }
                if ($attempt === 0 && ($deadline === null || $deadline - microtime(true) > 2)) usleep(1000000 + random_int(0, 200000));
            }
        }
        throw new RuntimeException('AI_TEMPORARILY_UNAVAILABLE');
    }
}
