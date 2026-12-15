<?php

namespace App\GraphQL\Resolvers;

use App\Services\Shipping\GhnService;
use GraphQL\Error\UserError;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GhnResolver
{
    public function __construct(private readonly GhnService $service) {}

    public function provinces(): array
    {
        return $this->resolve($this->service->provinces(...));
    }

    public function districts($_, array $args): array
    {
        return $this->resolve(fn () => $this->service->districts((int) $args['province_id']));
    }

    public function wards($_, array $args): array
    {
        return $this->resolve(fn () => $this->service->wards((int) $args['district_id']));
    }

    public function quote($_, array $args): array
    {
        return $this->resolve(fn () => $this->service->quote($args['input'] ?? []));
    }

    private function resolve(callable $operation): array
    {
        try {
            return $operation();
        } catch (HttpException $error) {
            $message = match ($error->getStatusCode()) {
                403 => str_contains($error->getMessage(), 'Token')
                    ? 'GHN từ chối xác thực hoặc quyền của cửa hàng. Vui lòng liên hệ quản trị.'
                    : 'GHN Staging chưa được phép trong môi trường ứng dụng hiện tại. Vui lòng liên hệ quản trị.',
                503 => 'Cấu hình kết nối GHN trên máy chủ chưa đầy đủ hoặc không hợp lệ. Vui lòng liên hệ quản trị.',
                504 => 'Không thể kết nối GHN. Vui lòng thử lại.',
                502 => 'GHN chưa trả dữ liệu hợp lệ. Vui lòng thử lại.',
                422 => str_starts_with($error->getMessage(), 'GHN:')
                    ? 'GHN từ chối dữ liệu. Vui lòng kiểm tra địa chỉ và thử lại.' : $error->getMessage(),
                default => 'Không thể thực hiện yêu cầu GHN. Vui lòng thử lại.',
            };
            throw new UserError($message);
        }
    }
}
