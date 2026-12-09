<?php

namespace App\Services\Ai;

class ProviderInput
{
    public function minimize(string $text): string
    {
        $text = preg_replace('/[a-z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[a-z0-9.-]+\.[a-z]{2,}/iu', '[email đã ẩn]', $text);
        $text = preg_replace('/((?:số điện thoại|điện thoại|sđt|phone)\s*:?\s*)\+?[\d .()-]{8,24}/iu', '$1[đã ẩn]', $text);
        $text = preg_replace('/((?:số tài khoản|stk|account number)\s*:?\s*)[\d -]{5,40}/iu', '$1[đã ẩn]', $text);
        $text = preg_replace('/((?:mật khẩu|password)\s*:\s*)\S+/iu', '$1[đã ẩn]', $text);
        return preg_replace('/((?:địa chỉ nhận hàng|địa chỉ giao hàng)\s*:\s*)[^\n]+/iu', '$1[đã ẩn]', $text);
    }
}
