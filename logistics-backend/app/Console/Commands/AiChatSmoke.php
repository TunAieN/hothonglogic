<?php

namespace App\Console\Commands;

use App\Services\Ai\{GeminiProvider, ChatToolRegistry};
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class AiChatSmoke extends Command
{
    protected $signature = 'ai-chat:smoke';
    protected $description = 'Small live Gemini connectivity and function-calling smoke test; never uses customer data';

    public function handle(GeminiProvider $provider, ChatToolRegistry $tools): int
    {
        $models = array_unique([config('ai_chat.model'), config('ai_chat.fallback_model')]);
        $failed = false;
        foreach ($models as $model) {
            config(['ai_chat.model' => $model, 'ai_chat.fallback_model' => null]);
            try {
                $reply = $provider->generate([['role' => 'user', 'parts' => [['text' => 'Dùng công cụ get_wallet_balance để kiểm tra số dư ví.']]]], 'Bạn là trợ lý QA. Bắt buộc gọi công cụ get_wallet_balance. Không tạo dữ liệu tài chính.', $tools->declarations(), (string) Str::uuid());
                $names = array_filter(array_map(fn ($p) => $p['functionCall']['name'] ?? null, $reply['content']['parts']));
                if (! in_array('get_wallet_balance', $names, true)) { $this->error($model.': FAIL function calling'); $failed = true; continue; }
                $this->info($model.': PASS generateContent + get_wallet_balance function calling');
            } catch (Throwable $error) {
                $this->error($model.': FAIL '.get_class($error));
                $failed = true;
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
