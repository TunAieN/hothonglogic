<?php

namespace App\Services\Notifications;

final class NotificationCatalog
{
    public const TYPES = [
        'order' => ['Đơn hàng', 'orders.read'], 'purchase' => ['Mua hàng', 'orders.read'],
        'deposit' => ['Đặt cọc', 'payment_vouchers.read'], 'payment' => ['Thanh toán', 'payment_vouchers.read'],
        'cn_warehouse' => ['Kho Trung Quốc', 'cn_packages.read'], 'vn_warehouse' => ['Kho Việt Nam', 'vn_warehouse.read'],
        'delivery' => ['Vận chuyển và giao nhận', 'shipping_tasks.read'],
        'information' => ['Bổ sung thông tin', 'customers.read'], 'support' => ['Hỗ trợ và sự cố', 'support_cases.read'],
        'general' => ['Thông báo chung', 'customers.read'],
    ];

    public static function templates(): array
    {
        $groups = [
            'order' => ['Cần xác nhận lại thông tin sản phẩm', 'Nhà cung cấp hết hàng', 'Sản phẩm thay đổi giá', 'Cần thay đổi màu sắc hoặc kích thước', 'Nhà cung cấp giao hàng chậm', 'Cần bổ sung link sản phẩm', 'Đơn hàng cần khách hàng xác nhận'],
            'deposit' => ['Nhắc hoàn thành đặt cọc'],
            'payment' => ['Nhắc thanh toán chi phí còn lại', 'Cần kiểm tra thông tin thanh toán', 'Thông báo cần đối chiếu giao dịch'],
            'cn_warehouse' => ['Kiện hàng đã được tiếp nhận', 'Kiện hàng cần kiểm tra thêm', 'Sai hoặc thiếu mã vận đơn', 'Phát hiện thiếu sản phẩm', 'Phát hiện hàng hư hỏng'],
            'vn_warehouse' => ['Hàng đã về kho Việt Nam'],
            'delivery' => ['Cần xác nhận địa chỉ', 'Cần bổ sung số điện thoại', 'Cần xác nhận phương thức nhận hàng', 'Hàng đang chờ giao', 'Giao hàng không thành công', 'Thay đổi lịch giao hàng'],
            'support' => ['Đã tiếp nhận yêu cầu hỗ trợ', 'Cần khách hàng bổ sung thông tin', 'Đề xuất phương án xử lý sự cố', 'Thông báo kết quả xử lý'],
            'general' => ['Lịch nghỉ lễ', 'Thay đổi thời gian làm việc', 'Thay đổi lịch vận chuyển', 'Thông báo chính sách dịch vụ', 'Thông báo bảo trì hệ thống'],
        ];
        $rows = [];
        foreach ($groups as $type => $titles) {
            foreach ($titles as $index => $title) {
                $financial = in_array($type, ['deposit', 'payment'], true);
                $rows[] = ['id' => $type.'-'.$index, 'type' => $type, 'title' => $title,
                    'body' => $financial ? 'Kính gửi Quý khách, '.$title.'. Vui lòng mở phiếu thanh toán đính kèm để kiểm tra thông tin và thực hiện tại chức năng thanh toán chính thức.' : 'Kính gửi Quý khách, '.$title.'.\n{{chi_tiet}}\nVui lòng liên hệ bộ phận hỗ trợ nếu cần thêm thông tin.'];
            }
        }

        return $rows;
    }
}
