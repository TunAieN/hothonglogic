<?php

namespace App\Services\Shipping;

use App\Models\DeliveryRequest;
use App\Models\VnPackage;
use Illuminate\Support\Collection;

final class GhnStagingRecipientPolicy
{
    public static function blockingReason(Collection $packages): ?string
    {
        $allowed = config('services.ghn.staging_recipient_account_ids', []);
        foreach ($packages as $package) {
            /** @var VnPackage $package */
            $order = $package->cnPackage?->order;
            $voucher = $package->paymentVoucher;
            $recipient = $voucher?->deliveryRequest;
            if (! $order || ! $voucher || ! $recipient?->address
                || (int) $order->customer_id <= 0 || (int) $order->customer_id !== (int) $voucher->customer_id
                || (int) $recipient->customer_id !== (int) $voucher->customer_id
                || ($recipient->order_id !== null && (int) $recipient->order_id !== (int) $order->id)
                || $recipient->delivery_method !== DeliveryRequest::METHOD_DELIVERY
                || strtolower((string) $recipient->preferred_carrier) !== 'ghn') {
                return 'Địa chỉ giao tận nơi bằng GHN chưa khớp đơn hàng hoặc phiếu thanh toán.';
            }
            $account = $order->submittedByCustomerAccount;
            if ($order->creation_source !== 'customer_portal' || ! $account || $account->status !== 'active'
                || (int) $account->customer_id !== (int) $order->customer_id || ! in_array((int) $account->id, $allowed, true)) {
                return 'Đơn hàng không thuộc tài khoản Customer Web được phép sử dụng dữ liệu trên GHN Staging.';
            }
            if (trim((string) $recipient->address->receiver_name) === '' || trim((string) $recipient->address->address_line) === ''
                || ! preg_match('/^(?:0|\+84)[35789][0-9]{8}$/D', trim((string) $recipient->address->receiver_phone))) {
                return 'Địa chỉ đã chốt thiếu tên, địa chỉ chi tiết hoặc số điện thoại hợp lệ.';
            }
            if ((int) $recipient->address->province_code <= 0 || (int) $recipient->address->district_code <= 0
                || trim((string) $recipient->address->ward_code) === '') {
                return 'Địa chỉ đã chốt thiếu mã tỉnh, quận hoặc phường cho GHN.';
            }
        }

        return null;
    }
}
