<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;

/** Shared by requests, isolated by credential hash and model; never stores credentials. */
class ProviderCircuit
{
    private function key(string $model): string
    {
        return 'ai-provider:'.hash('sha256', config('ai_chat.key').'|'.$model);
    }

    public function available(string $model): bool
    {
        $key = $this->key($model);
        if ((int) Cache::get($key.':until', 0) > time()) return false;
        return ! Cache::get($key.':was_open', false) || Cache::add($key.':probe', true, 15);
    }

    public function retryAfter(): int
    {
        $delays = array_map(fn ($model) => max(0, (int) Cache::get($this->key($model).':until', 0) - time()), array_unique(array_filter([config('ai_chat.model'), config('ai_chat.fallback_model')])));
        return $delays && min($delays) > 0 ? min($delays) : 0;
    }

    public function open(string $model, int $seconds): void
    {
        $seconds = max(1, min(86400, $seconds));
        Cache::put($this->key($model).':until', time() + $seconds, $seconds);
        Cache::put($this->key($model).':was_open', true, $seconds + 60);
        Cache::forget($this->key($model).':probe');
    }

    public function failed(string $model): void
    {
        $key = $this->key($model).':failures';
        Cache::add($key, 0, 120);
        if (Cache::increment($key) >= 2) $this->open($model, 30);
    }

    public function succeeded(string $model): void
    {
        Cache::forget($this->key($model).':failures');
        Cache::forget($this->key($model).':until');
        Cache::forget($this->key($model).':was_open');
        Cache::forget($this->key($model).':probe');
    }

    public function retrySeconds($response): int
    {
        $header = $response->header('Retry-After');
        $seconds = is_numeric($header) ? (int) $header : max(0, (strtotime($header ?: '') ?: time()) - time());
        foreach ($response->json('error.details') ?? [] as $detail) {
            if (preg_match('/^(\d+(?:\.\d+)?)s$/', $detail['retryDelay'] ?? '', $match)) $seconds = max($seconds, (int) ceil((float) $match[1]));
        }
        return max(60, min(86400, $seconds));
    }

    public function quotaMetadata($response): array
    {
        $quotas = [];
        foreach ($response->json('error.details') ?? [] as $detail) foreach ($detail['violations'] ?? [] as $violation) {
            $id = $violation['quotaId'] ?? '';
            if (preg_match('/^[a-zA-Z0-9_-]{1,150}$/', $id)) $quotas[] = $id;
        }
        return ['quota_ids' => array_values(array_unique($quotas)), 'retry_seconds' => $this->retrySeconds($response)];
    }
}
