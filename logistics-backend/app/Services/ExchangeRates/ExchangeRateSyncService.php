<?php

namespace App\Services\ExchangeRates;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Orders\OrderPricingService;
use App\Support\BusinessWriteGuard;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ExchangeRateSyncService
{
    public static function defaults(): array
    {
        return ['provider' => 'vietcombank', 'rate_type' => 'bank_sell', 'adjustment_mode' => 'fixed',
            'adjustment_value' => null, 'rounding_step' => 1, 'rounding_mode' => 'half_up',
            'effective_from' => null, 'effective_to' => null, 'max_change_percent' => null,
            'auto_sync' => true, 'manual_approval' => true, 'auto_apply' => false,
            'stale_action' => 'keep_active'];
    }

    public function ready(): bool
    {
        return Schema::hasTable('exchange_rate_policies') && Schema::hasTable('exchange_rate_observations')
            && Schema::hasTable('exchange_rate_sync_runs');
    }

    public function state(): array
    {
        $active = app(OrderPricingService::class)->getActiveExchangeRate();
        if (! $this->ready()) {
            return ['ready' => false, 'message' => 'Chờ phê duyệt migration tỷ giá. Tỷ giá khách hiện tại được giữ nguyên.',
                'policy' => json_encode(self::defaults()), 'policy_version' => 0, 'policy_approved_at' => null,
                'policy_approved_by' => null, 'active' => $active, 'observations' => [], 'runs' => []];
        }
        $policy = $this->policy();

        return ['ready' => true, 'message' => null, 'policy' => json_encode($policy['settings']),
            'policy_version' => $policy['version'], 'policy_approved_at' => $policy['approved_at'],
            'policy_approved_by' => $policy['approved_by'], 'active' => $active,
            'observations' => DB::table('exchange_rate_observations')->orderByDesc('id')->limit(100)->get()->map(function ($o) use ($policy) {
                if (! $o->exchange_rate_id) {
                    $o->policy_version = $policy['version'];
                    $o->suggested_customer_rate = $o->provider === $policy['settings']['provider']
                        && $o->rate_type === $policy['settings']['rate_type'] && $o->validation_status === 'valid'
                        ? $this->suggest($o->reference_rate, $policy['settings']) : null;
                }

                return $o;
            }),
            'runs' => DB::table('exchange_rate_sync_runs')->orderByDesc('id')->limit(30)->get()];
    }

    public function policy(bool $lock = false): array
    {
        $q = DB::table('exchange_rate_policies')->where('id', 1);
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($row, 503, 'Chưa khởi tạo chính sách tỷ giá.');

        return [...(array) $row, 'settings' => json_decode($row->settings, true, 32, JSON_THROW_ON_ERROR)];
    }

    public function savePolicy(array $input, int $version): array
    {
        $this->authorize();
        $settings = Validator::make(array_replace(self::defaults(), $input), [
            'provider' => ['required', Rule::in(['vietcombank', 'exchange_rate_api'])],
            'rate_type' => ['required', Rule::in(['bank_sell', 'market_reference'])],
            'adjustment_mode' => ['required', Rule::in(['fixed', 'percent'])],
            'adjustment_value' => ['nullable', 'numeric', 'between:-10000,10000'],
            'rounding_step' => ['required', 'integer', Rule::in([1, 5, 10, 50, 100])],
            'rounding_mode' => ['required', Rule::in(['half_up', 'ceil', 'floor'])],
            'effective_from' => ['nullable', 'date'], 'effective_to' => ['nullable', 'date', 'after:effective_from'],
            'max_change_percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'auto_sync' => ['required', 'boolean'], 'manual_approval' => ['required', 'boolean'],
            'auto_apply' => ['required', 'boolean'], 'stale_action' => ['required', Rule::in(['keep_active', 'block_new_locks'])],
        ])->validate();
        abort_unless(($settings['provider'] === 'vietcombank') === ($settings['rate_type'] === 'bank_sell'), 422, 'Nguồn và loại tỷ giá không tương ứng.');
        abort_if($settings['auto_apply'] && ($settings['manual_approval'] || $settings['adjustment_value'] === null
            || $settings['max_change_percent'] === null), 422, 'Tự áp dụng cần mức điều chỉnh, ngưỡng biến động và tắt duyệt từng lần.');

        return DB::transaction(function () use ($settings, $version) {
            $before = $this->policy(true);
            abort_unless($before['version'] === $version, 409, 'Chính sách đã đổi. Tải lại trước khi lưu.');
            DB::table('exchange_rate_policies')->where('id', 1)->update(['settings' => json_encode($settings),
                'version' => $version + 1, 'approved_at' => null, 'approved_by' => null, 'updated_at' => now()]);
            $this->audit('exchange_policy_saved', 'ExchangeRatePolicy', 1, $before, $this->policy());

            return $this->state();
        });
    }

    public function approvePolicy(int $version): array
    {
        $this->authorize();

        return DB::transaction(function () use ($version) {
            $before = $this->policy(true);
            abort_unless($before['version'] === $version, 409, 'Chính sách đã đổi. Tải lại trước khi duyệt.');
            abort_if($before['settings']['adjustment_value'] === null, 422, 'Cần cấu hình mức điều chỉnh (có thể nhập 0).');
            DB::table('exchange_rate_policies')->where('id', 1)->update(['approved_at' => now(), 'approved_by' => Auth::id(), 'updated_at' => now()]);
            $this->audit('exchange_policy_approved', 'ExchangeRatePolicy', 1, $before, $this->policy());

            return $this->state();
        });
    }

    public function sync(bool $scheduled = false): array
    {
        if (! $scheduled) {
            $this->authorize();
        }
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($this->ready(), 503, 'Chưa triển khai migration tỷ giá.');
        $lock = Cache::lock('exchange-rate-reference-sync', 120);
        abort_unless($lock->get(), 409, 'Một lượt đồng bộ tỷ giá đang chạy.');
        try {
            $p = $this->policy();
            if ($scheduled && ! $p['settings']['auto_sync']) {
                return $this->state();
            }
            $providers = $p['settings']['provider'] === 'vietcombank'
                ? [app(VietcombankRateProvider::class), app(ExchangeRateApiProvider::class)]
                : [app(ExchangeRateApiProvider::class), app(VietcombankRateProvider::class)];
            foreach ($providers as $provider) {
                $name = $provider->name();
                $recent = DB::table('exchange_rate_sync_runs')->where('provider', $name)->latest('id')->first();
                $latest = DB::table('exchange_rate_observations')->where('provider', $name)->orderByDesc('provider_updated_at')->first();
                $wait = $name === 'vietcombank' ? config('exchange_sync.vietcombank_interval_minutes', 60) : 60;
                $cached = $latest && $this->fresh($latest->provider_updated_at)
                    && ($name === 'exchange_rate_api' ? Carbon::parse($latest->next_update_at, 'UTC')->isFuture()
                        : Carbon::parse($latest->fetched_at, 'UTC')->addMinutes($wait)->isFuture());
                if ($cached) {
                    // Do not call again before the provider's update window.
                    if ($latest->validation_status === 'valid') {
                        if ($p['settings']['auto_apply'] && ! $p['settings']['manual_approval'] && $p['approved_at']
                            && $latest->provider === $p['settings']['provider'] && $latest->rate_type === $p['settings']['rate_type']) {
                            $this->tryAutomaticApply($latest->id, $p['version'], $name);
                        }
                        break;
                    }

                    continue;
                }
                if ($recent && Carbon::parse($recent->created_at, 'UTC')->addMinutes($wait)->isFuture()) {
                    continue;
                }
                try {
                    $data = $provider->fetch();
                    $observation = $this->record($data);
                    DB::table('exchange_rate_sync_runs')->insert(['provider' => $name,
                        'status' => $observation->validation_status, 'error_reason' => $observation->error_reason,
                        'observation_id' => $observation->id, 'created_at' => now()]);
                    Log::info('exchange_rate_reference_received', ['provider' => $name, 'observation_id' => $observation->id,
                        'rate_type' => $observation->rate_type, 'status' => $observation->validation_status]);
                } catch (\Throwable $e) {
                    // Do not log response bodies, credentials or arbitrary exception URLs.
                    $reason = $e instanceof \RuntimeException ? mb_substr($e->getMessage(), 0, 450) : 'Lỗi xử lý nguồn tỷ giá ('.class_basename($e).').';
                    Log::warning('exchange_rate_sync_failed', ['provider' => $name, 'reason' => $reason]);
                    DB::table('exchange_rate_sync_runs')->insert(['provider' => $name, 'status' => 'failed', 'error_reason' => $reason, 'created_at' => now()]);

                    continue;
                }
                if ($observation->validation_status !== 'valid') {
                    continue;
                }
                if ($p['settings']['auto_apply'] && ! $p['settings']['manual_approval'] && $p['approved_at']
                    && $data['provider'] === $p['settings']['provider'] && $data['rate_type'] === $p['settings']['rate_type']) {
                    // Approval and policy version are rechecked under the DB lock.
                    $this->tryAutomaticApply($observation->id, $p['version'], $name);
                }
                break;
            }

            return $this->state();
        } finally {
            $lock->release();
        }
    }

    public function record(array $data): object
    {
        return DB::transaction(function () use ($data) {
            $p = $this->policy(true);
            $status = 'valid';
            $reason = null;
            abort_unless(in_array($data['provider'] ?? '', ['vietcombank', 'exchange_rate_api'], true)
                && ($data['from_currency'] ?? '') === 'CNY' && ($data['to_currency'] ?? '') === 'VND'
                && (($data['provider'] === 'vietcombank' && $data['rate_type'] === 'bank_sell')
                    || ($data['provider'] === 'exchange_rate_api' && $data['rate_type'] === 'market_reference'))
                && is_numeric($data['reference_rate'] ?? null) && is_finite((float) $data['reference_rate'])
                && $data['reference_rate'] > 0 && $data['reference_rate'] < 1000000, 422, 'Dữ liệu tỷ giá không hợp lệ.');
            $date = Carbon::parse($data['provider_updated_at'], 'UTC');
            if (! $this->fresh($date)) {
                $status = 'stale';
                $reason = 'Dữ liệu nguồn cũ hoặc thời gian nằm trong tương lai.';
            }
            $same = DB::table('exchange_rate_observations')->where('provider', $data['provider'])
                ->where('rate_type', $data['rate_type'])->where('provider_updated_at', $data['provider_updated_at'])->first();
            if ($same) {
                abort_unless(BigDecimal::of($same->reference_rate)->isEqualTo(BigDecimal::of($data['reference_rate'])->toScale(6, RoundingMode::HALF_UP)), 422, 'Nguồn đổi giá tại cùng timestamp; cần kiểm tra.');

                return $same;
            }
            $previous = DB::table('exchange_rate_observations')->where('provider', $data['provider'])
                ->where('rate_type', $data['rate_type'])->where('validation_status', 'valid')->orderByDesc('provider_updated_at')->first();
            if ($previous && $date->lessThanOrEqualTo(Carbon::parse($previous->provider_updated_at, 'UTC'))) {
                $status = 'stale';
                $reason = 'Bản cập nhật cũ hơn dữ liệu đã nhận.';
            }
            if ($previous && $p['settings']['max_change_percent'] !== null
                && $this->change($data['reference_rate'], $previous->reference_rate) > (float) $p['settings']['max_change_percent']) {
                $status = 'review';
                $reason = 'Biến động nguồn vượt ngưỡng; cần xem xét, không tự áp dụng.';
            }
            $matches = $data['provider'] === $p['settings']['provider'] && $data['rate_type'] === $p['settings']['rate_type'];
            $id = DB::table('exchange_rate_observations')->insertGetId([...$data,
                'fetched_at' => now(), 'validation_status' => $status, 'error_reason' => $reason,
                'policy_version' => $p['version'],
                'suggested_customer_rate' => $matches && $status === 'valid' ? $this->suggest($data['reference_rate'], $p['settings']) : null]);

            return DB::table('exchange_rate_observations')->find($id);
        });
    }

    public function suggest(string $reference, array $settings): ?string
    {
        if ($settings['adjustment_value'] === null) {
            return null;
        }
        $rate = BigDecimal::of($reference);
        $adjustment = BigDecimal::of((string) $settings['adjustment_value']);
        $rate = $settings['adjustment_mode'] === 'fixed' ? $rate->plus($adjustment)
            : $rate->multipliedBy(BigDecimal::of(1)->plus($adjustment->dividedBy(100, 8, RoundingMode::HALF_UP)));
        $mode = match ($settings['rounding_mode']) {
            'ceil' => RoundingMode::CEILING, 'floor' => RoundingMode::FLOOR, default => RoundingMode::HALF_UP
        };
        $rate = $rate->dividedBy($settings['rounding_step'], 0, $mode)->multipliedBy($settings['rounding_step']);
        abort_unless($rate->isPositive() && $rate->isLessThan('1000000'), 422, 'Tỷ giá đề xuất ngoài giới hạn an toàn.');

        return (string) $rate->toScale(4);
    }

    public function apply(int $id, bool $automatic = false, ?int $version = null): array
    {
        if (! $automatic) {
            $this->authorize();
        }
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($id, $automatic, $version) {
            $p = $this->policy(true);
            $o = DB::table('exchange_rate_observations')->lockForUpdate()->find($id);
            abort_unless($o, 404);
            if ($o->exchange_rate_id) {
                return $this->state();
            }
            $s = $p['settings'];
            abort_unless($p['approved_at'] && $p['version'] === $version, 422, 'Cần duyệt chính sách và tải lại đề xuất theo phiên bản hiện tại.');
            abort_unless($o->provider === $s['provider'] && $o->rate_type === $s['rate_type'], 422, 'Nguồn dự phòng khác loại chỉ dùng tham khảo; cần đổi và duyệt chính sách.');
            abort_unless($o->validation_status === 'valid' && $this->fresh($o->provider_updated_at), 422, 'Dữ liệu cũ hoặc bất thường; không được áp dụng.');
            abort_if(DB::table('exchange_rate_observations')->where('provider', $o->provider)->where('rate_type', $o->rate_type)
                ->where('provider_updated_at', '>', $o->provider_updated_at)->exists(), 422, 'Đã có dữ liệu mới hơn.');
            abort_if($automatic && (! $s['auto_apply'] || $s['manual_approval'] || $s['max_change_percent'] === null), 422, 'Chưa cho phép tự động áp dụng.');
            abort_if(($s['effective_from'] && Carbon::parse($s['effective_from'])->isFuture())
                || ($s['effective_to'] && Carbon::parse($s['effective_to'])->isPast()), 422, 'Chính sách chưa hoặc hết hiệu lực.');
            $suggested = $this->suggest($o->reference_rate, $s);
            abort_unless($suggested !== null, 422, 'Chưa cấu hình điều chỉnh.');
            $pricing = app(OrderPricingService::class);
            $active = $pricing->getActiveExchangeRate();
            abort_if($automatic && $active && $this->change($suggested, $active->rate) > (float) $s['max_change_percent'], 422, 'Biến động giá khách vượt ngưỡng, giữ tỷ giá active.');
            $actor = $automatic ? User::findOrFail($p['approved_by']) : Auth::user();
            app(PermissionService::class)->authorize($actor, 'exchange_rates.update');
            $rate = $pricing->createExchangeRate(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => $suggested,
                'is_active' => true, 'effective_from' => now(), 'effective_to' => $s['effective_to']], $actor);
            DB::table('exchange_rate_observations')->where('id', $id)->update(['approved_at' => now(),
                'approved_by' => $actor->id, 'suggested_customer_rate' => $suggested, 'exchange_rate_id' => $rate->id, 'policy_version' => $p['version']]);
            $this->audit($automatic ? 'exchange_rate_auto_applied' : 'exchange_rate_approved', 'ExchangeRate', $rate->id,
                $active?->toArray(), ['observation_id' => $id, 'policy_version' => $p['version'], 'rate' => $suggested], $actor->id);

            return $this->state();
        });
    }

    public function referenceHealth(): array
    {
        if (! $this->ready()) {
            return ['reference_stale' => true, 'reference_checked_at' => null, 'rate_attribution_url' => null];
        }
        $p = $this->policy();
        $latest = DB::table('exchange_rate_observations')->where('provider', $p['settings']['provider'])
            ->where('rate_type', $p['settings']['rate_type'])->where('validation_status', 'valid')->orderByDesc('provider_updated_at')->first();
        $active = app(OrderPricingService::class)->getActiveExchangeRate();
        $marketBased = $active && DB::table('exchange_rate_observations')->where('exchange_rate_id', $active->id)->where('provider', 'exchange_rate_api')->exists();

        return ['reference_stale' => ! $latest || ! $this->fresh($latest->provider_updated_at),
            'rate_attribution_url' => $marketBased ? 'https://www.exchangerate-api.com' : null,
            'reference_checked_at' => $latest ? Carbon::parse($latest->fetched_at, 'UTC')->toIso8601String() : null];
    }

    private function tryAutomaticApply(int $id, int $version, string $provider): void
    {
        try {
            $this->apply($id, true, $version);
        } catch (HttpException $e) {
            $reason = mb_substr($e->getMessage(), 0, 450);
            DB::table('exchange_rate_sync_runs')->insert(['provider' => $provider, 'status' => 'review',
                'error_reason' => $reason, 'observation_id' => $id, 'created_at' => now()]);
            Log::warning('exchange_rate_auto_apply_held', ['provider' => $provider, 'observation_id' => $id, 'reason' => $reason]);
        }
    }

    public function assertCanLock(): void
    {
        if (! $this->ready()) {
            return;
        }
        $p = $this->policy();
        abort_if($p['approved_at'] && $p['settings']['stale_action'] === 'block_new_locks'
            && $this->referenceHealth()['reference_stale'], 422, 'Nguồn tỷ giá đã cũ; chính sách yêu cầu đồng bộ trước khi chốt đơn mới.');
    }

    private function fresh(string|Carbon $date): bool
    {
        $date = Carbon::parse($date, 'UTC');

        return $date->betweenIncluded(now('UTC')->subHours(config('exchange_sync.max_age_hours', 72)), now('UTC')->addMinutes(5));
    }

    private function change(string $new, string $old): float
    {
        return abs(((float) $new / (float) $old - 1) * 100);
    }

    private function authorize(): void
    {
        app(PermissionService::class)->authorize(Auth::user(), 'exchange_rates.update');
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($this->ready(), 503, 'Chưa triển khai migration tỷ giá.');
    }

    private function audit(string $action, string $type, int $id, ?array $before, array $after, ?int $actor = null): void
    {
        AuditLog::create(['user_id' => $actor ?? Auth::id(), 'action' => $action, 'entity_type' => $type,
            'entity_id' => (string) $id, 'before_data' => $before, 'after_data' => $after,
            'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'created_at' => now()]);
    }
}
