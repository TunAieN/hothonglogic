<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/** Classifies the speech act, not a business tool. The model selects semantic tools within the capability boundary. */
class ChatTurnPolicy
{
    public function classify(string $message): string
    {
        $text = Str::lower(Str::ascii($message));
        $text = str_replace('viettrung order', 'viettrung', $text);
        if (preg_match('/\b(khoan|đừng|chưa|ngừng)\s+(?:(?:vội|tự)\s+)?(gửi|tạo|nộp|xác nhận)\b/ui', $message) || preg_match('/^(dung|chua|ngung)\s+(gui|tao|nop)\b/', $text)) return 'pause';
        $procedure = preg_match('/\b(o dau|vao dau|giao dien nao|trang nao|muc nao|nut nao|the nao|lam sao|cach nao|la gi|khac nhau|nhu the nao)\b/', $text);
        if (! $procedure && preg_match('/\b(soan|ban nhap|mo form|chuan bi noi dung|chuan bi yeu cau|tao yeu cau|gui khieu nai|gui yeu cau ho tro)\b/', $text)) return 'draft';
        $resource = preg_match('/\b(don|kien|van don|phieu|giao dich|ho so|so du|cong no|no|vi|cod|khoan|phi|thanh toan|parcel|order|voucher|balance|debt)\b/', $text);
        $personal = preg_match('/\b(toi|em|cua toi|tai khoan toi|tai khoan cua toi|cho toi|giup toi|giup em|tra gium|tk em|gan nhat|vua roi|vua noi|khoan con thieu|don do|phieu do|cac kien do|my|this order|that voucher)\b/', $text);
        $personal = $personal || preg_match('/^(xem|tra cuu|kiem tra|track|check|show)\b/', $text);
        $code = preg_match('/\b[a-z0-9]+[-_][a-z0-9_-]+\b/', $text);
        $definition = preg_match('/\b(la gi|khac nhau|khac.*the nao|giong.*khong|o dau|vao dau|theo quy trinh|nhap vao)\b/', $text);
        if ($resource && ($personal || $code) && ! $definition && (! $procedure || $code)) return 'lookup';
        if (preg_match('/^(xin chao|chao|hello|hi|cam on|thanks)[.!\s]*$/', $text)) return 'conversation';
        return 'guidance';
    }

    public function declarations(array $all, string $mode): array
    {
        if ($mode === 'guidance') return array_values(array_filter($all, fn ($tool) => in_array($tool['name'], ['get_public_guidance','get_pricing_policy','get_shipping_options','estimate_shipping_cost','get_payment_methods'], true)));
        return array_values(array_filter($all, fn ($tool) => $tool['name'] !== 'prepare_support_request' || $mode === 'draft'));
    }
}
