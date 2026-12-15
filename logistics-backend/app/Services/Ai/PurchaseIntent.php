<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/** Public purchase preferences only. Never authorizes an order, handoff or payment. */
class PurchaseIntent
{
    public function normalize(string $message): string
    {
        $text = Str::lower(Str::ascii($message));
        $text = preg_replace('/\b(ko|khongg|khongg?|hok|hong|k)\b/', 'khong', $text);
        $text = preg_replace('/\b(nv|nhan vienn)\b/', 'nhan vien', $text);
        $text = preg_replace('/\b(datj|datt)\b/', 'dat', $text);
        $text = preg_replace('/\b(giup|gium|dum)\b/', 'ho', $text);
        return preg_replace('/\s+/', ' ', $text);
    }

    public function explicit(string $message): ?string
    {
        $t = $this->normalize($message);
        // Scope negation to its object; a later explicit preference wins.
        if (preg_match('/\b(khong (?:can|muon|nho) (?:nhan vien|ben ban).*tu (?:dat|lam)|(?:gio|thoi|doi y|chuyen sang) (?:toi |minh |em )?(?:muon )?tu dat)\b/', $t)) return 'self';
        if (preg_match('/\b(khong (?:muon|can) (?:tu dat|tu tao|dung extension|cai extension|huong dan)|khong biet dat|nhan vien.*(?:dat|mua|tao|ho tro|chon|bao gia)|(?:nho|can|muon).*ben (?:ban|minh).*(?:mua|dat|ho)|ben (?:ban|minh).*(?:dat|mua) ho|(?:dat|mua) ho luon|gui (?:link|anh).*nhan vien|gui link.*(?:dat|mua) ho)\b/', $t)) return 'staff';
        if (preg_match('/\b(nguoi that|gap nhan vien|lien he.*(?:nhan vien|zalo|telegram)|noi chuyen.*nhan vien)\b/', $t)) return 'contact';
        if (preg_match('/\b((?:ho tro|tu van|ho).*chon (?:san pham|hang)|tim (?:san pham|hang).*ho)\b/', $t)) return 'selection';
        if (preg_match('/\b(bao gia|xin gia)\b/', $t)) return 'quote';
        if (preg_match('/\b(tu van.*truoc|chua biet mua|can tu van|tu van truoc khi dat)\b/', $t)) return 'consultation';
        if (preg_match('/\b(tu dat|cach dat hang|dat hang kieu gi|dat hang the nao|tao yeu cau mua ho)\b/', $t)) return 'self';
        return null;
    }

    public function resolve(string $message, array $history): ?array
    {
        $t = $this->normalize($message);
        // Concrete personal lookups remain with authenticated tools, even in a staff conversation.
        if (preg_match('/\b(?:[a-z]+[-_]\d+|so du|cong no|phieu (?:do|vua|gan)|don (?:do|vua|gan)|da chuyen|da thanh toan|tra cuu|kiem tra (?:don|phieu))\b/', $t)) return null;
        if (preg_match('/\b(toi co duoc|tai khoan (?:toi|cua toi)|toi (?:co )?du dieu kien|han muc|toi con (?:phai )?thanh toan bao nhieu)\b/', $t)
            && preg_match('/\b(cod|tra sau|thanh toan|tien|phi)\b/', $t)) return null;
        $intent = $this->explicit($message);
        $previous = null;
        foreach (array_reverse($history) as $turn) {
            if (($turn['role'] ?? '') !== 'user') continue;
            $candidate = $this->explicit($turn['text'] ?? '');
            if (in_array($candidate, ['staff', 'self'], true)) { $previous = $candidate; break; }
        }
        $followup = preg_match('/\b(link|https?|anh|mau|size|sku|so luong|chiec|cai|doi|chua co|dat coc|thanh toan|tra sau|cod|nhan hang|van chuyen|nhanh|thuong|tai kho|tan noi|theo doi|tao xong|phi|bao gia|chon san pham)\b/', $t);
        if (! $intent && $previous === 'staff' && $followup) $intent = 'staff';
        if (in_array($intent, ['quote', 'selection', 'consultation'], true) && $previous === 'staff') $intent = 'staff';
        if (! $intent) return null;
        $topic = ['self' => 'purchase', 'staff' => 'staff_purchase', 'contact' => 'contacts', 'selection' => 'product_selection', 'quote' => 'purchase_quote', 'consultation' => 'purchase_consultation'][$intent];
        if ($intent === 'staff') {
            if (preg_match('/\b(dat coc|thanh toan|tra sau|cod|nhan hang.*tra|mien coc)\b/', $t)) $topic = 'staff_purchase_payments';
            elseif (preg_match('/\b(van chuyen|nhanh|thuong|tai kho|tan noi)\b/', $t)) $topic = 'staff_purchase_delivery';
            elseif (preg_match('/\b(theo doi|tao xong|xem don)\b/', $t)) $topic = 'staff_purchase_tracking';
            elseif (preg_match('/\b(bao gia|phi|ty gia|ti gia)\b/', $t)) $topic = 'purchase_quote';
        }
        return ['intent' => $intent, 'topic' => $topic];
    }

    public function nextStep(string $message, array $history): string
    {
        $userTexts = array_map(fn ($turn) => ($turn['role'] ?? '') === 'user' ? ($turn['text'] ?? '') : '', $history);
        $t = $this->normalize(implode(' ', [...$userTexts, $message]));
        $hasLink = (bool) preg_match('~https?://\S+~', $t);
        $hasImage = (bool) preg_match('/\b(gui anh|anh san pham|hinh san pham)\b/', $t);
        $hasVariant = (bool) preg_match('/\b(mau|size|sku|kich thuoc|phan loai)\b/', $t);
        $hasQuantity = (bool) preg_match('/\b(so luong\s*\d+|\d+\s*(cai|chiec|doi|bo|san pham))\b/', $t);
        $ack = $hasLink ? 'Bạn đã gửi link trong cuộc trò chuyện; hãy dùng lại link đó khi liên hệ nhân viên.' : ($hasImage ? 'Bạn có thể gửi ảnh sản phẩm trực tiếp qua kênh nhân viên bên dưới để được kiểm tra; ảnh chưa thay thế link/SKU khi xác nhận mua.' : 'Trước tiên, bạn có thể gửi link hoặc ảnh/thông tin sản phẩm cần mua qua kênh nhân viên bên dưới.');
        if ($hasLink || $hasImage) {
            if (! $hasVariant) $ack .= ' Bạn muốn chọn màu hoặc kích thước nào?';
            elseif (! $hasQuantity) $ack .= ' Bạn muốn mua bao nhiêu sản phẩm?';
            else $ack .= ' Bạn đã nêu phân loại và số lượng; nhân viên sẽ cần kiểm tra lại với shop trước khi xác nhận.';
        }
        return $ack;
    }
}
