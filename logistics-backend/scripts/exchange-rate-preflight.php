<?php

use App\Services\ExchangeRates\ProviderHttp;
use App\Services\ExchangeRates\VietcombankRateProvider;
use App\Services\Orders\OrderPricingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::selectOne('SELECT DATABASE() db, @@port port, @@version version, CURRENT_USER() account');
echo json_encode($db).PHP_EOL;
foreach (['exchange_rates', 'orders', 'order_items', 'payment_vouchers', 'exchange_rate_policies', 'exchange_rate_observations', 'exchange_rate_sync_runs'] as $table) {
    echo $table.': '.(Schema::hasTable($table) ? 'exists' : 'absent').PHP_EOL;
}
echo 'active='.json_encode(app(OrderPricingService::class)->getActiveExchangeRate()?->only(['id', 'rate', 'effective_from'])).PHP_EOL;
if (in_array('--xml-shape', $argv, true)) {
    $body = ProviderHttp::get(VietcombankRateProvider::URL);
    $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
    echo 'VCB timestamp='.(string) $xml->DateTime.PHP_EOL;
    foreach ($xml->Exrate as $row) {
        if ((string) $row['CurrencyCode'] === 'CNY') {
            echo $row->asXML().PHP_EOL;
        }
    }
}
