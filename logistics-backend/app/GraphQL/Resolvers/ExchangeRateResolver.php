<?php

namespace App\GraphQL\Resolvers;

use App\Services\ExchangeRates\ExchangeRateSyncService;
use App\Services\Orders\OrderPricingService;

class ExchangeRateResolver
{
    public function syncState()
    {
        return app(ExchangeRateSyncService::class)->state();
    }

    public function syncReferences()
    {
        return app(ExchangeRateSyncService::class)->sync();
    }

    public function savePolicy($_, array $args)
    {
        $settings = json_decode($args['settings'], true, 32, JSON_THROW_ON_ERROR);
        abort_unless(is_array($settings), 422, 'Chính sách không hợp lệ.');

        return app(ExchangeRateSyncService::class)->savePolicy($settings, $args['version']);
    }

    public function approvePolicy($_, array $args)
    {
        return app(ExchangeRateSyncService::class)->approvePolicy($args['version']);
    }

    public function approveReference($_, array $args)
    {
        return app(ExchangeRateSyncService::class)->apply((int) $args['id'], false, $args['version']);
    }

    public function __construct(private readonly OrderPricingService $service) {}

    public function list($_, array $args)
    {
        return $this->service->listExchangeRates($args['filter'] ?? []);
    }

    public function active()
    {
        return $this->service->getActiveExchangeRate();
    }

    public function create($_, array $args)
    {
        return $this->service->createExchangeRate($args['input'] ?? []);
    }

    public function activate($_, array $args)
    {
        return $this->service->activateExchangeRate($args['id']);
    }

    public function deactivate($_, array $args)
    {
        return $this->service->deactivateExchangeRate($args['id']);
    }
}
