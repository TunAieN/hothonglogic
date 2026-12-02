<?php

use App\Http\Controllers\ChinaPurchaseEvidenceController;
use App\Http\Controllers\CrossBorderOrderController;
use App\Http\Controllers\GhnStagingWebhookController;
use App\Http\Controllers\PartnerBatchCostController;
use App\Http\Controllers\PartnerTransportController;
use App\Http\Controllers\SepayWebhookController;
use App\Http\Controllers\VnPackageEvidenceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'throttle:60,1'])->group(function () {
    Route::prefix('support-cases')->controller(\App\Http\Controllers\SupportCaseController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('options', 'options');
        Route::get('{case}', 'show')->whereNumber('case');
        Route::get('{case}/attachments/{attachment}', 'download')->whereNumber(['case', 'attachment']);
        Route::middleware('business.writes')->group(function () {
            Route::post('/', 'store');
            Route::post('warehouse', 'warehouse');
            Route::post('notifications/{notification}/read', 'readNotification')->whereNumber('notification');
            Route::post('{case}/sync-source', 'syncSource')->whereNumber('case');
            Route::post('{case}/update', 'update')->whereNumber('case');
            Route::post('{case}/messages', 'message')->whereNumber('case');
            Route::post('{case}/attachments', 'upload')->whereNumber('case');
            Route::post('{case}/cancel-order', 'cancel')->whereNumber('case');
            Route::post('{case}/refunds', 'refund')->whereNumber('case');
            Route::post('{case}/refunds/{refund}', 'refundAction')->whereNumber(['case', 'refund']);
        });
    });
    Route::prefix('shipping-rate-workspace')->controller(\App\Http\Controllers\ShippingRateWorkspaceController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('quote', 'quote');
        Route::get('commercial-readiness', 'commercialReadiness');
        Route::post('preview-draft', 'previewDraft');
        Route::post('preview-catalogue', 'previewCatalogue');
        Route::post('save-catalogue', 'saveCatalogue')->middleware('business.writes');
        Route::post('save', 'save')->middleware('business.writes');
        Route::post('deactivate', 'deactivate')->middleware('business.writes');
    });
    Route::get('cn-batches/{batch}/partner-cost', [PartnerBatchCostController::class, 'show'])->whereNumber('batch');
    Route::post('cn-batches/{batch}/partner-cost/confirm', [PartnerBatchCostController::class, 'confirm'])->whereNumber('batch')->middleware('business.writes');
    Route::get('orders/{order}/cross-border', [CrossBorderOrderController::class, 'show'])->whereNumber('order');
    Route::patch('orders/{order}/cross-border', [CrossBorderOrderController::class, 'update'])->whereNumber('order')->middleware('business.writes');
    Route::prefix('partner-transport')->controller(PartnerTransportController::class)->group(function () {
        Route::get('/', 'workspace');
        Route::get('batches/{batch}/review', 'review')->whereNumber('batch');
        Route::middleware('business.writes')->group(function () {
            Route::post('batches', 'create');
            Route::put('batches/{batch}/progress', 'saveProgress')->whereNumber('batch');
            Route::post('batches/{batch}/dispatch', 'dispatch')->whereNumber('batch');
        });
    });
});

Route::post('orders/{order}/china-purchases/shop-sources', [ChinaPurchaseEvidenceController::class, 'shopSources'])
    ->whereNumber('order')->middleware(['auth:api', 'throttle:20,1']);

Route::post('orders/{order}/china-purchases/verify-shop', [ChinaPurchaseEvidenceController::class, 'verifyShop'])
    ->whereNumber('order')->middleware(['auth:api', 'throttle:20,1']);

Route::post('orders/{order}/china-purchases', [ChinaPurchaseEvidenceController::class, 'submit'])
    ->whereNumber('order')->middleware(['auth:api', 'throttle:20,1']);

Route::prefix('china-purchases/{purchase}')->middleware(['auth:api', 'throttle:60,1'])
    ->whereNumber('purchase')->controller(ChinaPurchaseEvidenceController::class)->group(function () {
        Route::get('/', 'show');
        Route::put('shipping', 'shipping');
        Route::post('evidence', 'upload');
        Route::get('evidence/{evidence}', 'original')->whereNumber('evidence');
        Route::post('evidence/{evidence}/withdraw', 'withdraw')->whereNumber('evidence');
    });

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware(['auth:sanctum', 'business.writes'])->group(function () {
    Route::post('/vietnam-warehouse/packages/{vnPackage}/evidences', [VnPackageEvidenceController::class, 'store']);
    Route::delete('/vietnam-warehouse/packages/{vnPackage}/evidences/{evidence}', [VnPackageEvidenceController::class, 'destroy']);
});

Route::post('/webhooks/sepay', SepayWebhookController::class)->middleware('throttle:120,1');
Route::post('/webhooks/ghn-staging', GhnStagingWebhookController::class)->middleware('throttle:120,1');
