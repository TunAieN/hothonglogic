<?php

namespace App\Services\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChatHistoryStore
{
    public function conversation(Request $request): object
    {
        $private = $request->is('customer-portal/chat/*');
        $account = $private ? $request->user('customer') : null;
        if (! $request->session()->has('ai_chat_guest_id')) $request->session()->put('ai_chat_guest_id', (string) Str::uuid());
        $owner = $account ? 'account:'.$account->getAuthIdentifier().':customer:'.$account->customer_id : 'guest:'.hash_hmac('sha256', $request->session()->get('ai_chat_guest_id'), config('app.key'));
        $db = DB::connection('ai_chat');
        $query = $db->table('ai_conversations')->where('owner_key', $owner)->where('expires_at', '>', now());
        $row = $query->latest('updated_at')->first();
        if ($row) return $row;
        $data = ['id' => (string) Str::uuid(), 'owner_key' => $owner, 'customer_account_id' => $account?->getAuthIdentifier(), 'customer_id' => $account?->customer_id,
            'expires_at' => now()->addMinutes($account ? 43200 : config('ai_chat.retention_minutes')), 'created_at' => now(), 'updated_at' => now()];
        $db->table('ai_conversations')->insert($data);
        return (object) $data;
    }

    public function messages(Request $request): array
    {
        $conversation = $this->conversation($request);
        return DB::connection('ai_chat')->table('ai_messages')->where('conversation_id', $conversation->id)->latest('id')->limit(config('ai_chat.history_turns') * 2)->get()->reverse()
            ->map(fn ($row) => json_decode(Crypt::decryptString($row->encrypted_payload), true, 512, JSON_THROW_ON_ERROR))->values()->all();
    }

    public function replay(Request $request, string $id): ?array
    {
        $conversation = $this->conversation($request);
        $row = DB::connection('ai_chat')->table('ai_messages')->where('conversation_id', $conversation->id)->where('request_id', $id)->where('role', 'assistant')->first();
        return $row ? json_decode(Crypt::decryptString($row->encrypted_payload), true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function append(Request $request, string $id, array $user, array $assistant): void
    {
        $conversation = $this->conversation($request);
        $db = DB::connection('ai_chat');
        $db->transaction(function () use ($db, $conversation, $id, $user, $assistant) {
            foreach ([$user, $assistant] as $message) $db->table('ai_messages')->insertOrIgnore(['conversation_id' => $conversation->id, 'request_id' => $id, 'role' => $message['role'], 'encrypted_payload' => Crypt::encryptString(json_encode($message, JSON_UNESCAPED_UNICODE)), 'created_at' => now()]);
            $db->table('ai_conversations')->where('id', $conversation->id)->update(['updated_at' => now()]);
            // Bound retained messages as well as provider context. Old private data does not accumulate indefinitely.
            $keep = $db->table('ai_messages')->where('conversation_id', $conversation->id)->latest('id')->limit(config('ai_chat.history_turns') * 2)->pluck('id');
            $db->table('ai_messages')->where('conversation_id', $conversation->id)->whereNotIn('id', $keep)->delete();
        });
    }

    public function clear(Request $request): void
    {
        DB::connection('ai_chat')->table('ai_conversations')->where('id', $this->conversation($request)->id)->delete();
    }
}
