<?php

use App\Http\Controllers\ChinaPurchaseEvidenceController;
use App\Http\Controllers\CustomerAddressController;
use App\Http\Controllers\CustomerAuthController;
use App\Http\Controllers\CustomerFinanceController;
use App\Http\Controllers\CustomerLogisticsController;
use App\Http\Controllers\CustomerOrderCancellationController;
use App\Http\Controllers\CustomerPaymentCollectionController;
use App\Http\Controllers\CustomerProductLookupController;
use App\Http\Controllers\CustomerProductMetadataController;
use App\Http\Controllers\CustomerPurchaseController;
use App\Http\Controllers\PublicPricingController;
use App\Http\Controllers\SupportCaseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Public read-only pricing; web middleware supplies the optional customer session.
Route::prefix('customer-portal/public-pricing')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [PublicPricingController::class, 'index']);
    Route::post('purchase-fee', [\App\Http\Controllers\PurchaseFeeController::class, 'publicQuote']);
    Route::get('estimate', [PublicPricingController::class, 'estimate'])->middleware('throttle:30,1');
    Route::post('estimate', [PublicPricingController::class, 'estimate'])->middleware('throttle:30,1');
    Route::get('domestic/locations/{kind}', [PublicPricingController::class, 'domesticLocations']);
    Route::get('domestic/services', [PublicPricingController::class, 'domesticServices']);
    Route::post('domestic/quote', [PublicPricingController::class, 'domesticQuote'])->middleware('throttle:20,1');
});

Route::prefix('customer-portal')->middleware(['auth:customer', 'customer.session.current', 'throttle:120,1'])->group(function () {
    Route::get('orders/{order}/value-added-services', [\App\Http\Controllers\CustomerValueAddedController::class, 'index'])->whereNumber('order');
    Route::get('value-added-tasks/{task}/evidence/{index}', [\App\Http\Controllers\CustomerValueAddedController::class, 'evidence'])->whereNumber(['task', 'index']);
    Route::post('value-added-tasks/{task}/fee-consent', [\App\Http\Controllers\CustomerValueAddedController::class, 'decideFeeConsent'])
        ->whereNumber('task')->middleware(['business.writes', 'throttle:20,1']);
    Route::post('value-added-tasks/{task}/parcel-consent', [\App\Http\Controllers\CustomerValueAddedController::class, 'acceptParcelScope'])
        ->whereNumber('task')->middleware(['business.writes', 'throttle:20,1,vas-parcel-consent:']);
    Route::prefix('consignments')->controller(\App\Http\Controllers\ConsignmentController::class)->group(function () {
        Route::get('options', 'options');
        Route::post('estimate', 'estimate')->middleware('throttle:20,1,consignment-estimate:');
        Route::get('/', 'index');
        Route::get('{order}', 'show')->whereNumber('order');
        Route::post('/', 'store')->middleware(['business.writes', 'throttle:10,1,consignment-create:']);
        Route::put('{order}/trackings', 'trackings')->whereNumber('order')->middleware('business.writes');
        Route::put('{order}/declaration', 'amend')->whereNumber('order')->middleware('business.writes');
        Route::post('services/{service}/cancel', 'cancelService')->whereNumber('service')->middleware('business.writes');
    });
    Route::post('orders/{order}/value-added-services', [\App\Http\Controllers\ConsignmentController::class, 'requestService'])
        ->whereNumber('order')->middleware('business.writes');
    Route::prefix('support-cases')->controller(SupportCaseController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('options', 'options');
        Route::get('request-options', 'requestOptions');
        Route::get('{case}', 'show')->whereNumber('case');
        Route::get('{case}/attachments/{attachment}', 'download')->whereNumber(['case', 'attachment']);
        Route::middleware('business.writes')->group(function () {
            Route::post('/', 'store')->middleware('throttle:10,1,support-case-create:');
            Route::post('{case}/messages', 'message')->whereNumber('case');
            Route::post('{case}/attachments', 'upload')->whereNumber('case');
            Route::post('{case}/withdraw', 'withdraw')->whereNumber('case');
            Route::post('{case}/plan-decision', 'decidePlan')->whereNumber('case');
        });
    });
    Route::get('orders/{order}/self-cancellation', [CustomerOrderCancellationController::class, 'eligibility'])->whereNumber('order');
    Route::post('orders/{order}/self-cancel', [CustomerOrderCancellationController::class, 'cancel'])->whereNumber('order')->middleware(['business.writes', 'throttle:10,1']);
    Route::get('orders/{order}/cancellation-eligibility', [SupportCaseController::class, 'eligibility'])->whereNumber('order');
    Route::get('product-metadata', CustomerProductMetadataController::class)->middleware('throttle:20,1');
    Route::get('product-lookups', [CustomerProductLookupController::class, 'index']);
    Route::get('product-lookups/{lookup}', [CustomerProductLookupController::class, 'show'])->whereNumber('lookup');
    Route::get('orders', [CustomerPurchaseController::class, 'orders']);
    Route::get('purchase-checkout/options', [CustomerPurchaseController::class, 'checkoutOptions']);
    Route::get('dashboard-analytics', [CustomerPurchaseController::class, 'dashboardAnalytics']);
    Route::get('warehouse-packages', [CustomerLogisticsController::class, 'index']);
    Route::get('warehouse-packages/{package}', [CustomerLogisticsController::class, 'show'])->whereNumber('package');
    Route::get('tracking', [CustomerLogisticsController::class, 'tracking']);
    Route::get('finance/summary', [CustomerFinanceController::class, 'summary']);
    Route::get('finance/ledger', [CustomerFinanceController::class, 'ledger']);
    Route::get('finance/payment-vouchers', [CustomerFinanceController::class, 'vouchers']);
    Route::get('finance/payment-vouchers/{voucher}', [CustomerFinanceController::class, 'voucher'])->whereNumber('voucher');
    Route::get('finance/payment-vouchers/{voucher}/collection', [CustomerPaymentCollectionController::class, 'show'])->whereNumber('voucher');
    Route::get('finance/payment-intents', [CustomerFinanceController::class, 'intents']);
    Route::get('notifications', [CustomerFinanceController::class, 'notifications']);
    Route::get('finance/payment-intents/{reference}', [CustomerFinanceController::class, 'intentStatus'])->where('reference', '[A-Z0-9]+');
    Route::get('pricing', [CustomerFinanceController::class, 'pricing']);
    Route::post('pricing/estimate', [CustomerFinanceController::class, 'estimate'])->middleware('throttle:30,1');
    Route::get('orders/{order}/shipments', [CustomerLogisticsController::class, 'orderShipments'])->whereNumber('order');
    Route::get('orders/{order}', [CustomerPurchaseController::class, 'showOrder'])->whereNumber('order');
    Route::get('orders/{order}/history', [CustomerPurchaseController::class, 'orderHistory'])->whereNumber('order');
    Route::get('orders/{order}/purchase-evidence/{evidence}', [ChinaPurchaseEvidenceController::class, 'customerImage'])->whereNumber(['order', 'evidence']);
    Route::get('addresses', [CustomerAddressController::class, 'index']);
    Route::get('address-locations/provinces', [CustomerAddressController::class, 'provinces']);
    Route::get('address-locations/districts', [CustomerAddressController::class, 'districts']);
    Route::get('address-locations/wards', [CustomerAddressController::class, 'wards']);

    Route::middleware('business.writes')->group(function () {
        Route::post('purchase-requests', [CustomerPurchaseController::class, 'submitPurchaseRequest']);
        Route::put('orders/{order}/checkout', [CustomerPurchaseController::class, 'updateCheckout'])->whereNumber('order');
        Route::post('orders/{order}/cross-border/accept', [CustomerPurchaseController::class, 'acceptCrossBorderProposal'])->whereNumber('order');
        Route::post('addresses', [CustomerAddressController::class, 'store']);
        Route::put('addresses/{address}', [CustomerAddressController::class, 'update'])->whereNumber('address');
        Route::delete('addresses/{address}', [CustomerAddressController::class, 'destroy'])->whereNumber('address');
        Route::post('addresses/{address}/default', [CustomerAddressController::class, 'setDefault'])->whereNumber('address');
        Route::post('product-lookups', [CustomerProductLookupController::class, 'store'])->middleware('throttle:10,1');
        Route::post('finance/top-up-intents', [CustomerFinanceController::class, 'createTopupIntent'])->middleware('throttle:10,1,customer-finance-write:');
        Route::post('finance/payment-vouchers/wallet-checkout', [CustomerFinanceController::class, 'payVouchersFromWallet'])->middleware('throttle:10,1,customer-finance-write:');
        Route::post('finance/payment-vouchers/{voucher}/sepay-intents', [CustomerFinanceController::class, 'createVoucherSepayIntent'])->whereNumber('voucher')->middleware('throttle:10,1,customer-finance-write:');
        Route::post('finance/payment-vouchers/{voucher}/wallet-payments', [CustomerFinanceController::class, 'payVoucherFromWallet'])->whereNumber('voucher')->middleware('throttle:10,1,customer-finance-write:');
        Route::post('finance/payment-vouchers/{voucher}/collection', [CustomerPaymentCollectionController::class, 'store'])->whereNumber('voucher')->middleware('throttle:10,1');
        Route::delete('finance/payment-vouchers/{voucher}/collection', [CustomerPaymentCollectionController::class, 'cancel'])->whereNumber('voucher')->middleware('throttle:10,1');
        Route::post('finance/payment-vouchers/{voucher}/collection/receipt', [CustomerPaymentCollectionController::class, 'confirmReceipt'])->whereNumber('voucher')->middleware('throttle:10,1');
        Route::post('notifications/read-all', [CustomerFinanceController::class, 'markAllNotificationsRead'])->middleware('throttle:30,1');
        Route::post('notifications/{notification}/read', [CustomerFinanceController::class, 'markNotificationRead'])->whereNumber('notification')->middleware('throttle:60,1');
    });
});

Route::get('/health', fn () => response()
    ->json(['status' => 'ok'])
    ->header('Cache-Control', 'no-store'));

// Separate public and authenticated AI entry points; all mutations retain web CSRF protection.
Route::prefix('customer-portal/public-chat')->middleware('throttle:10,1,ai-public:')->group(function () {
    Route::post('messages/{id}/feedback', [\App\Http\Controllers\AiChatController::class, 'feedback']);
    Route::get('state', [\App\Http\Controllers\AiChatController::class, 'state']);
    Route::post('messages', [\App\Http\Controllers\AiChatController::class, 'message'])->block(150, 1);
    Route::delete('history', [\App\Http\Controllers\AiChatController::class, 'clear'])->block(150, 1);
});
Route::prefix('customer-portal/chat')->middleware(['auth:customer', 'customer.session.current', 'throttle:20,1,ai-private:'])->group(function () {
    Route::post('messages/{id}/feedback', [\App\Http\Controllers\AiChatController::class, 'feedback']);
    Route::get('handoffs/{token}', [\App\Http\Controllers\AiChatController::class, 'handoff']);
    Route::get('state', [\App\Http\Controllers\AiChatController::class, 'state']);
    Route::post('messages', [\App\Http\Controllers\AiChatController::class, 'message'])->block(150, 1);
    Route::delete('history', [\App\Http\Controllers\AiChatController::class, 'clear'])->block(150, 1);
});

Route::prefix('customer-auth')->middleware('throttle:60,1')->group(function () {
    Route::post('register', [CustomerAuthController::class, 'register']);
    Route::post('login', [CustomerAuthController::class, 'login']);
    Route::post('resend-verification', [CustomerAuthController::class, 'resendVerification']);
    Route::get('verify/{token}', [CustomerAuthController::class, 'verify'])->name('customer-auth.verify');
    Route::post('forgot-password', [CustomerAuthController::class, 'forgotPassword']);
    Route::post('reset-password', [CustomerAuthController::class, 'resetPassword']);
    Route::middleware(['auth:customer', 'customer.session.current'])->group(function () {
        Route::get('me', [CustomerAuthController::class, 'me']);
        Route::post('logout', [CustomerAuthController::class, 'logout']);
        Route::post('change-password', [CustomerAuthController::class, 'changePassword']);
    });
});
