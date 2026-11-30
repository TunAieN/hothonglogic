<?php

namespace App\Services\Shipping;

use App\Support\DatabaseSafetyGuard;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingEnvironment
{
    public static function authorize(bool $requireCreate = true): void
    {
        if (! app()->environment(['local', 'testing', 'development'])
            || config('services.ghn.mode') !== 'test'
            || config('services.ghn.staging_credentials_confirmed') !== true
            || ($requireCreate && (config('services.ghn.staging_create_order_enabled') !== true || ! self::isolated()))) {
            throw new HttpException(403, 'GHN Staging chưa được bật hoặc chưa xác nhận thông tin xác thực.');
        }
    }

    public static function isolated(): bool
    {
        $connection = config('database.default');
        try {
            if (! in_array($connection, ['mysql', 'sqlite'], true)) {
                return false;
            }
            $target = DB::connection($connection)->getConfig();
            if (isset($target['read']) || isset($target['write']) || $target['driver'] !== $connection) {
                return false;
            }
            DatabaseSafetyGuard::assertSafeTestDatabase($connection, $target['database'] ?? null, config('database.test_database_name'),
                $target['host'] ?? null, $target['port'] ?? null, config('database.test_database_host'),
                config('database.test_database_port'), $target['username'] ?? null, config('database.test_database_username'));

            return true;
        } catch (LogicException) {
            return false;
        }
    }

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing', 'development'])
            && config('services.ghn.mode') === 'test'
            && config('services.ghn.staging_credentials_confirmed') === true
            && config('services.ghn.staging_create_order_enabled') === true
            && rtrim((string) config('services.ghn.test_base_url'), '/') === GhnClient::STAGING_URL
            && self::isolated();
    }

    public static function addressesMatch(?string $warehouse, ?string $shop): bool
    {
        $normalize = static fn (?string $value): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value ?? '') ?? ''));

        return $normalize($warehouse) !== '' && $normalize($warehouse) === $normalize($shop);
    }
}
