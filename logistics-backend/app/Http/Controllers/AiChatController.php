<?php

namespace App\Http\Controllers;

use App\Services\Ai\ChatOrchestrator;
use App\Services\Ai\ChatHistoryStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiChatController extends Controller
{
    public function __construct(private ChatHistoryStore $store) {}
    private function identity(Request $request): string
    {
        return $request->is('customer-portal/chat/*') ? 'account:'.$request->user('customer')->getAuthIdentifier() : 'guest';
    }

    private function history(Request $request): array
    {
        return $this->store->messages($request);
    }

    public function state(Request $request)
    {
        $enabled = config('ai_chat.enabled') && filled(config('ai_chat.key')) && ($this->identity($request) !== 'guest' || config('ai_chat.public_enabled'));
        try {
            return response()->json(['enabled' => $enabled, 'messages' => $enabled ? array_map(fn ($m) => $this->present($m), $this->history($request)) : []])->header('Cache-Control', 'no-store, private');
        } catch (Throwable $error) {
            return $this->failure($error, (string) Str::uuid());
        }
    }

    public function clear(Request $request)
    {
        try {
            $this->store->clear($request);
            return response()->json(['messages' => []])->header('Cache-Control', 'no-store, private');
        } catch (Throwable $error) {
            return $this->failure($error, (string) Str::uuid());
        }
    }

    public function handoff(Request $request, string $token)
    {
        abort_unless(Str::isUuid($token), 404);
        $conversation = $this->store->conversation($request);
        $row = \Illuminate\Support\Facades\DB::connection('ai_chat')->table('ai_handoffs')->where('conversation_id', $conversation->id)->where('token', $token)->first();
        abort_unless($row && $row->encrypted_payload, 404);
        return response()->json(['draft' => json_decode(Crypt::decryptString($row->encrypted_payload), true, 512, JSON_THROW_ON_ERROR)])->header('Cache-Control', 'no-store, private');
    }

    public function feedback(Request $request, string $id)
    {
        abort_unless(Str::isUuid($id), 404);
        $data = $request->validate(['rating' => 'required|in:useful,unhelpful']);
        $conversation = $this->store->conversation($request);
        $db = \Illuminate\Support\Facades\DB::connection('ai_chat');
        abort_unless($db->table('ai_messages')->where('conversation_id', $conversation->id)->where('request_id', $id)->where('role', 'assistant')->exists(), 404);
        $db->table('ai_feedback')->updateOrInsert(['conversation_id' => $conversation->id, 'request_id' => $id], ['rating' => $data['rating'], 'created_at' => now()]);
        return response()->json(['rating' => $data['rating']])->header('Cache-Control', 'no-store, private');
    }

    public function message(Request $request, ChatOrchestrator $chat)
    {
        $private = $this->identity($request) !== 'guest';
        abort_unless(config('ai_chat.enabled') && filled(config('ai_chat.key')) && ($private || config('ai_chat.public_enabled')), 503, 'Trợ lý AI đang tạm nghỉ. Vui lòng dùng kênh hỗ trợ khác.');
        $data = $request->validate(['message' => 'required|string|max:2000', 'request_id' => 'required|uuid']);
        abort_if(trim($data['message']) === '', 422);
        $correlation = (string) Str::uuid();
        // Join browser request IDs to provider logs without logging prompts,
        // credentials, session IDs or customer data.
        Log::info('ai_chat.request', ['request_id' => $data['request_id'], 'correlation_id' => $correlation]);
        try {
            $history = $this->history($request);
            if ($replay = $this->store->replay($request, $data['request_id'])) return response()->json(['message' => $this->present($replay), 'replayed' => true])->header('Cache-Control', 'no-store, private');
            $reply = $chat->reply($data['message'], $history, $request, $private, $correlation);
            $reply = app(\App\Services\Ai\ChatPresentation::class)->localize($reply, $data['message'], $history);
            $user = ['id' => $data['request_id'].'-user', 'role' => 'user', 'text' => trim($data['message']), 'cards' => []];
            $assistant = ['id' => $data['request_id'], 'role' => 'assistant', 'correlation_id' => $correlation, ...$reply];
            $this->store->append($request, $data['request_id'], $user, $assistant);
            return response()->json(['message' => $this->present($assistant)])->header('Cache-Control', 'no-store, private')->header('X-Request-ID', $correlation);
        } catch (Throwable $error) {
            return $this->failure($error, $correlation);
        }
    }

    private function present(array $message): array
    {
        return array_diff_key($message, ['_references' => true]);
    }

    private function failure(Throwable $error, string $correlation)
    {
        // Never log exception messages or request/response bodies; provider errors may contain secrets.
        Log::warning('ai_chat.failed', ['correlation_id' => $correlation, 'exception_type' => get_class($error)]);
        $retry = app(\App\Services\Ai\ProviderCircuit::class)->retryAfter();
        $response = response()->json(['code' => 'AI_UNAVAILABLE', 'message' => 'Trợ lý AI chưa thể trả lời lúc này. Bạn có thể thử lại hoặc liên hệ Zalo, Telegram.', 'correlation_id' => $correlation, 'retry_after_seconds' => $retry, 'reason' => $retry ? 'provider_circuit_open' : 'provider_error'], 503)->header('Cache-Control', 'no-store, private')->header('X-Request-ID', $correlation);
        if ($retry) $response->header('Retry-After', $retry);
        return $response;
    }
}
