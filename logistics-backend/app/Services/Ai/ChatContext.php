<?php

namespace App\Services\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Server-only references live in encrypted conversation messages, never in Gemini payloads. */
class ChatContext
{
    public function previous(Request $request, string $kind): array
    {
        foreach (array_reverse($request->attributes->get('ai_chat_history', [])) as $turn) {
            $refs = array_values(array_filter($turn['_references'] ?? [], fn ($r) => ($r['kind'] ?? '') === $kind));
            if ($refs) return $refs;
        }
        return [];
    }

    public function code(array $args, Request $request, string $kind): string
    {
        $text = (string) $request->input('message', '');
        // A code explicitly supplied now must never fall back to an older owned resource.
        preg_match_all('/\b[A-Za-z0-9]+[-_][A-Za-z0-9_-]+\b/u', $text, $codes);
        $codes[0] = array_values(array_filter($codes[0], fn ($code) => preg_match('/[A-Za-z]/', $code)));
        if (count($codes[0]) === 1) return $codes[0][0];
        if (isset($args['code']) && trim($args['code']) !== '') return trim($args['code']);
        $normal = Str::lower(Str::ascii($text));
        $ref = $args['reference'] ?? (preg_match('/\b(do|vua|tren|gan nhat|khoan con thieu)\b/', $normal) ? 'last' : null);
        if (! $ref) return '';
        $refs = $this->previous($request, $kind);
        if (count($refs) === 1 || $ref === 'latest' || str_contains($normal, 'gan nhat')) return $refs[0]['code'] ?? '';
        return ''; // Ambiguous selection: show choices, never guess among multiple resources.
    }

    public function providerSummary(array $turn): string
    {
        $kinds = array_values(array_unique(array_column($turn['_references'] ?? [], 'kind')));
        return 'Kết quả riêng đã hiển thị cho khách. Tham chiếu server có thể dùng (reference=last hoặc latest): '.implode(', ', $kinds).'. Không đoán mã, ID hoặc số tiền; gọi lại tool để đọc dữ liệu mới.';
    }

    public function draft(Request $request): array
    {
        $texts = array_column(array_filter($request->attributes->get('ai_chat_history', []), fn ($t) => ($t['role'] ?? '') === 'user'), 'text');
        $current = trim((string) $request->input('message'));
        $texts[] = $current;
        $description = count($texts) === 1 ? $current : "Nội dung khách hàng cung cấp trong hội thoại:\n".implode("\n\n", $texts);
        abort_if(mb_strlen($description) > 10000, 422, 'Nội dung bản nháp quá dài. Vui lòng chọn phần mô tả cần gửi.');
        return ['title' => mb_substr($texts[0] ?? $current, 0, 255), 'description' => $description,
            'type' => preg_match('/\bhuy\b.*\bdon\b/', Str::lower(Str::ascii(implode(' ', $texts)))) ? 'cancel' : 'support', 'order' => ''];
    }
}
