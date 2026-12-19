<?php

use App\Http\Controllers\AssignedSupportWorkController;
use App\Http\Controllers\ChinaPurchaseEvidenceController;
use App\Http\Controllers\CrossBorderOrderController;
use App\Http\Controllers\GhnStagingWebhookController;
use App\Http\Controllers\PartnerBatchCostController;
use App\Http\Controllers\CustomsTaxFinanceController;
use App\Http\Controllers\PartnerTransportController;
use App\Http\Controllers\PurchaseOwnershipController;
use App\Http\Controllers\SepayWebhookController;
use App\Http\Controllers\ShippingRateWorkspaceController;
use App\Http\Controllers\SupportCaseController;
use App\Http\Controllers\SupportModuleController;
use App\Http\Controllers\VnPackageEvidenceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'throttle:60,1', 'support.qa'])->group(function () {
    Route::get('cn-batches/{batch}/import-tax', [\App\Http\Controllers\BatchImportTaxController::class, 'show'])->whereNumber('batch');
    Route::post('cn-batches/{batch}/import-tax', [\App\Http\Controllers\BatchImportTaxController::class, 'store'])->whereNumber('batch')->middleware('business.writes');
    Route::post('cn-batches/{batch}/import-tax/confirm', [\App\Http\Controllers\BatchImportTaxController::class, 'confirm'])->whereNumber('batch')->middleware('business.writes');
    Route::get('cn-batches/{batch}/journey', [\App\Http\Controllers\BatchJourneyController::class, 'show'])->whereNumber('batch');
    Route::post('cn-batches/{batch}/journey', [\App\Http\Controllers\BatchJourneyController::class, 'store'])->whereNumber('batch')->middleware('business.writes');
    Route::get('cn-batches/{batch}/journey/documents/{evidence}', [\App\Http\Controllers\BatchJourneyController::class, 'document'])->whereNumber(['batch', 'evidence']);
    Route::prefix('consignment-operations')->controller(\App\Http\Controllers\ConsignmentOperationsController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('warehouses', 'warehouses');
        Route::get('orders/{order}', 'show')->whereNumber('order');
        Route::get('tasks/{task}/evidence/{index}', 'evidence')->whereNumber(['task', 'index']);
        Route::post('orders/{order}/storage-reminder', 'storageReminder')->whereNumber('order')->middleware('business.writes');
        Route::post('orders/{order}/deposit-preview', 'depositPreview')->whereNumber('order');
        Route::middleware('business.writes')->group(function () {
            Route::post('orders/{order}/shipping-deposit', 'deposit')->whereNumber('order');
            Route::post('orders/{order}/storage-unclaimed', 'reportUnclaimedStorage')->whereNumber('order');
            Route::post('orders/{order}/service-proposal', 'proposeService')->whereNumber('order');
            Route::post('packages/{package}/verify', 'verify')->whereNumber('package');
            Route::post('packages/{package}/measure', 'measure')->whereNumber('package');
            Route::post('tasks/{task}/complete', 'complete')->whereNumber('task');
            Route::post('tasks/{task}/fee-consent', 'sendFeeConsent')->whereNumber('task')->middleware('throttle:20,1');
            Route::post('tasks/{task}/evidence', 'upload')->whereNumber('task');
            Route::post('tasks/{task}/evidence/remove', 'removeEvidence')->whereNumber('task');
            Route::post('warehouses/{warehouse}', 'warehouse')->whereNumber('warehouse');
        });
    });
    Route::prefix('value-added-rates')->controller(\App\Http\Controllers\ValueAddedRateController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('preview', 'preview');
        Route::post('save', 'save')->middleware('business.writes');
        Route::post('services/{service}', 'service')->whereNumber('service')->middleware('business.writes');
        Route::post('{card}/transition', 'transition')->whereNumber('card')->middleware('business.writes');
    });
    Route::prefix('purchase-fees')->controller(\App\Http\Controllers\PurchaseFeeController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('report', 'report');
        Route::get('orders/{order}', 'order')->whereNumber('order');
        Route::post('preview', 'preview');
        Route::post('save', 'save')->middleware('business.writes');
        Route::post('{card}/transition', 'transition')->whereNumber('card')->middleware('business.writes');
    });
    Route::get('purchase-ownership', [PurchaseOwnershipController::class, 'index']);
    Route::get('orders/{order}/purchase-owner', [PurchaseOwnershipController::class, 'show'])->whereNumber('order');
    Route::post('orders/{order}/receive', [PurchaseOwnershipController::class, 'receive'])->whereNumber('order')->middleware('business.writes');
    Route::post('orders/{order}/purchase-owner', [PurchaseOwnershipController::class, 'update'])->whereNumber('order')->middleware('business.writes');
    foreach (['customer-support', 'incident-management'] as $module) {
        Route::prefix($module)->controller(SupportCaseController::class)->group(function () use ($module) {
            Route::get('/', 'index');
            Route::get('options', 'options');
            Route::get('request-options', 'requestOptions');
            Route::get('{case}', 'show')->whereNumber('case');
            Route::middleware('business.writes')->group(function () use ($module) {
                if ($module === 'incident-management') {
                    Route::post('/', [SupportModuleController::class, 'store']);
                } else {
                    Route::post('/', 'store');
                }
                Route::post('{case}/links', [SupportModuleController::class, 'link'])->whereNumber('case');
                Route::post('{case}/update', 'update')->whereNumber('case');
                if ($module === 'customer-support') {
                    Route::post('{case}/claim', 'claim')->whereNumber('case');
                }
                Route::post('{case}/messages', 'message')->whereNumber('case');
                Route::post('{case}/attachments', 'upload')->whereNumber('case');
                Route::post('{case}/work-items', 'work')->whereNumber('case');
                Route::post('{case}/work-items/{work}', 'work')->whereNumber(['case', 'work']);
                Route::post('{case}/resolution', 'resolution')->whereNumber('case');
            });
        });
    }
    Route::post('wallet-cancellations/{case}/refunds/{refund}', [\App\Http\Controllers\WalletCancellationController::class, 'advanceRefund'])->whereNumber(['case', 'refund'])->middleware('business.writes');
    Route::post('wallet-cancellations/{case}/reject', [\App\Http\Controllers\WalletCancellationController::class, 'reject'])->whereNumber('case')->middleware('business.writes');
    Route::get('wallet-cancellations/orders', [\App\Http\Controllers\WalletCancellationController::class, 'orders']);
    Route::get('wallet-cancellations', [\App\Http\Controllers\WalletCancellationController::class, 'index']);
    Route::post('wallet-cancellations', [\App\Http\Controllers\WalletCancellationController::class, 'store'])->middleware('business.writes');
    Route::post('wallet-cancellations/{case}/finish', [\App\Http\Controllers\WalletCancellationController::class, 'finish'])->whereNumber('case')->middleware('business.writes');
    Route::prefix('support-cases')->controller(SupportCaseController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('options', 'options');
        Route::get('request-options', 'requestOptions');
        Route::get('approvals', [\App\Http\Controllers\SupportApprovalController::class,'index']);
        Route::get('approvals/{approval}', [\App\Http\Controllers\SupportApprovalController::class,'show'])->whereNumber('approval');
        Route::post('approvals/{approval}/decision', [\App\Http\Controllers\SupportApprovalController::class,'decide'])->whereNumber('approval')->middleware('business.writes');
        Route::post('approvals/{approval}/review', [\App\Http\Controllers\SupportApprovalController::class,'review'])->whereNumber('approval')->middleware('business.writes');
        Route::get('work-context', [AssignedSupportWorkController::class, 'context']);
        Route::get('{case}/qa-simulation', [\App\Http\Controllers\SupportQaSimulationController::class, 'show'])->whereNumber('case');
        Route::get('my-work', [AssignedSupportWorkController::class, 'index']);
        Route::get('my-work/{work}', [AssignedSupportWorkController::class, 'show'])->whereNumber('work');
        Route::get('my-work/{work}/evidence', [AssignedSupportWorkController::class, 'evidence'])->whereNumber('work');
        Route::get('{case}', 'show')->whereNumber('case');
        Route::get('{case}/attachments/{attachment}', 'download')->whereNumber(['case', 'attachment']);
        Route::get('{case}/financial-adjustments','financialAdjustments')->whereNumber('case');
        Route::post('{case}/financial-adjustments/preview','financialAdjustmentPreview')->whereNumber('case');
        Route::middleware('business.writes')->group(function () {
            Route::post('/', 'store');
            Route::post('warehouse', 'warehouse');
            Route::post('notifications/{notification}/read', 'readNotification')->whereNumber('notification');
            Route::post('my-work/{work}/transfer', [AssignedSupportWorkController::class, 'transfer'])->whereNumber('work');
            Route::post('{case}/qa-simulation', [\App\Http\Controllers\SupportQaSimulationController::class, 'store'])->whereNumber('case');
            Route::post('{case}/sync-source', 'syncSource')->whereNumber('case');
            Route::post('{case}/update', 'update')->whereNumber('case');
            Route::post('{case}/claim', 'claim')->whereNumber('case');
            Route::post('{case}/messages', 'message')->whereNumber('case');
            Route::post('{case}/attachments', 'upload')->whereNumber('case');
            Route::post('{case}/warehouse-evidence', 'linkEvidence')->whereNumber('case');
            Route::post('{case}/linked-evidence', 'linkedEvidence')->whereNumber('case');
            Route::post('{case}/cancel-order', 'cancel')->whereNumber('case');
            Route::post('{case}/refunds', 'refund')->whereNumber('case');
            Route::post('{case}/financial-adjustments','financialAdjustment')->whereNumber('case');
            Route::post('{case}/financial-adjustments/{adjustment}/action','financialAdjustmentAction')->whereNumber(['case','adjustment']);
            Route::post('{case}/financial-adjustments/{adjustment}/reversal','financialAdjustmentReversal')->whereNumber(['case','adjustment']);
            Route::post('{case}/refunds/{refund}', 'refundAction')->whereNumber(['case', 'refund']);
            Route::post('{case}/work-items', 'work')->whereNumber('case');
            Route::post('{case}/work-items/{work}', 'work')->whereNumber(['case', 'work']);
            Route::post('{case}/resolution', 'resolution')->whereNumber('case');
            Route::post('{case}/work-results', 'reviewWorkResult')->whereNumber('case');
            Route::post('{case}/publish-plan', 'publishPlan')->whereNumber('case');
            Route::post('{case}/value-added-change', 'executeValueAddedChange')->whereNumber('case');
            Route::post('{case}/consignment-change', 'executeConsignmentChange')->whereNumber('case');
            Route::post('{case}/link-context', 'linkContext')->whereNumber('case');
            Route::post('{case}/request-info', 'requestInfo')->whereNumber('case');
            Route::post('{case}/reopen', 'reopen')->whereNumber('case');
            Route::post('my-work/{work}/claim', [AssignedSupportWorkController::class, 'claim'])->whereNumber('work');
            Route::post('my-work/{work}/cooperate', [AssignedSupportWorkController::class, 'cooperate'])->whereNumber('work');
            Route::post('my-work/{work}/update', [AssignedSupportWorkController::class, 'update'])->whereNumber('work');
            Route::post('my-work/{work}/attachments', 'assignedUpload')->whereNumber('work');
            Route::post('{case}/links', [SupportModuleController::class, 'link'])->whereNumber('case');
        });
    });
    Route::prefix('shipping-rate-workspace')->controller(ShippingRateWorkspaceController::class)->group(function () {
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
    Route::get('reports/customs-tax', [CustomsTaxFinanceController::class, 'report']);
    Route::get('reports/customs-tax/{batch}', [CustomsTaxFinanceController::class, 'details'])->whereNumber('batch');
    Route::get('cn-batches/{batch}/partner-customs-tax', [CustomsTaxFinanceController::class, 'partner'])->whereNumber('batch');
    Route::post('cn-batches/{batch}/partner-customs-tax', [CustomsTaxFinanceController::class, 'record'])->whereNumber('batch')->middleware('business.writes');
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
