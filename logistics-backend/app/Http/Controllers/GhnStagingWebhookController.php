<?php

namespace App\Http\Controllers;

use App\Services\Shipping\GhnStagingDispatchService;
use App\Services\Shipping\GhnStagingEnvironment;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;

final class GhnStagingWebhookController
{
    public function __invoke(Request $request, GhnStagingDispatchService $service): Response
    {
        abort_unless(config('services.ghn.staging_webhook_enabled') === true && GhnStagingEnvironment::enabled(), 404);
        $secret = (string) config('services.ghn.staging_webhook_secret');
        abort_unless(strlen($secret) >= 32 && hash_equals($secret, (string) $request->header('X-VietTrung-GHN-Staging')), 401);
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless(Schema::hasTable('ghn_staging_dispatches'), 503);
        $validated = $request->validate([
            'ShopID' => 'required|integer|min:1',
            'OrderCode' => 'required|string|max:50',
            'ClientOrderCode' => 'required|string|max:50',
            'Time' => 'required|string|max:40',
            'Type' => 'required|in:create,switch_status,update_weight,update_cod,update_fee,update_payment_type,cod,update_partial_return',
            'Status' => 'required|string|max:40',
            'CODAmount' => 'sometimes|integer|min:0',
            'CODTransferDate' => 'sometimes|nullable|string|max:40',
            'IsPartialReturn' => 'sometimes|nullable|boolean',
            'PartialReturnCode' => 'sometimes|nullable|string|max:50',
        ]);
        $service->acceptWebhook($validated);

        return response()->noContent();
    }
}
