<?php

namespace App\Services\Shipping;

use App\Models\ShippingRate;
use Illuminate\Support\Facades\DB;

/** Shared by REST and legacy GraphQL mutations. Issued documents retain their rows. */
final class RateMutationSafety
{
    public static function assertEditable(ShippingRate $rate): void
    {
        abort_if(! $rate->cross_border_service_id || ! $rate->cross_border_route_id, 409,
            'Bảng giá luồng cũ chỉ được tra cứu; không sửa hoặc ngừng áp dụng tại module này.');
        abort_if($rate->status === 'active' || DB::table('payment_voucher_packages')->where('shipping_rate_id', $rate->id)->exists(), 409,
            'Bảng giá đang áp dụng hoặc đã dùng trên chứng từ. Hãy tạo phiên bản mới.');
    }
}
