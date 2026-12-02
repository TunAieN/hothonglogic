<?php

/** Local QA HTTP preview. Every fixture is rolled back after each request. */
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
if (PHP_SAPI !== 'cli-server' || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (! str_starts_with($path, '/customer-portal/public-pricing') && $path !== '/sanctum/csrf-cookie') {
    http_response_code(404);
    exit;
}
// Separate environment, cache and storage. No edit to .env, production flags or connection.
foreach (['APP_ENV'=>'testing', 'APP_CONFIG_CACHE'=>'bootstrap/cache/config.pricing-preview.php',
    'APP_SERVICES_CACHE'=>'bootstrap/cache/services.qa.php', 'APP_PACKAGES_CACHE'=>'bootstrap/cache/packages.qa.php',
    'LARAVEL_STORAGE_PATH'=>'storage/qa', 'SESSION_COOKIE'=>'vt_pricing_qa', 'SESSION_DRIVER'=>'file',
    'CACHE_DRIVER'=>'array', 'TELESCOPE_ENABLED'=>'false', 'PULSE_ENABLED'=>'false'] as $key=>$value) {
    putenv($key.'='.$value); $_ENV[$key]=$value; $_SERVER[$key]=$value;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$request=Illuminate\Http\Request::capture();
$app->instance('request',$request);
$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$db=config('database.connections.mysql');
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase(config('database.default'), $db['database'], 'logistics_system_test',
    $db['host'], $db['port'], '127.0.0.1', 3311, $db['username'], 'viettrung_qa_runner');
$identity=DB::selectOne('SELECT DATABASE() db,@@port port,CURRENT_USER() account');
if ($identity->db !== 'logistics_system_test' || (int)$identity->port !== 3311 || $identity->account !== 'viettrung_qa_runner@127.0.0.1') {
    throw new RuntimeException('Refusing fixture outside approved QA database.');
}
config(['pricing_quote.qa_demo'=>true, 'cross_border.enabled'=>true, 'cross_border.customer_billing_enabled'=>true,
    'session.domain'=>null,
    'database.test_database_username'=>'viettrung_qa_runner',
    'business.writes_enabled'=>false, 'business.financial_writes_enabled'=>false, 'telescope.enabled'=>false, 'pulse.enabled'=>false]);
// Reuse already confirmed staging credentials in memory only, never production credentials.
$source=\Dotenv\Dotenv::createArrayBacked(base_path(),'.env')->load();
$pickupAddress=null;
$pickupMap=null;
if (($source['GHN_MODE']??'')==='test' && filter_var($source['GHN_STAGING_CREDENTIALS_CONFIRMED']??false,FILTER_VALIDATE_BOOLEAN)) {
    $maps=json_decode($source['GHN_STAGING_WAREHOUSE_PICKUPS']??'{}',true)?:[];
    $configuredPickup=collect($maps)->first();
    $stageShop=(int)($source['GHN_STAGING_SANDBOX_SHOP_ID']??($configuredPickup['shop_id']??0));
    config(['services.ghn.mode'=>'test','services.ghn.test_base_url'=>App\Services\Shipping\GhnClient::STAGING_URL,'services.ghn.token'=>$source['GHN_STAGING_TOKEN']??null,
        'services.ghn.shop_id'=>$stageShop,
        'services.ghn.from_district_id'=>(int)($source['GHN_STAGING_SANDBOX_DISTRICT_ID']??($configuredPickup['district_id']??0)),
        'services.ghn.from_ward_code'=>$source['GHN_STAGING_SANDBOX_WARD_CODE']??($configuredPickup['ward_code']??''),
        'services.ghn.staging_credentials_confirmed'=>true]);
    $pickupMap=collect($maps)->first(fn($m)=>(int)($m['shop_id']??0)===(int)config('services.ghn.shop_id'));
    if($pickupMap){
        $shop=collect(app(App\Services\Shipping\GhnClient::class)->quoteShops())->first(fn($s)=>(int)($s['_id']??0)===(int)config('services.ghn.shop_id'));
        $pickupAddress=$shop['address']??null;
        config(['pricing_quote.warehouse_pickups'=>[980001=>$pickupMap]]);
    }
}
unset($source);
DB::beginTransaction();
try {
    // Stable, reserved identifiers let separate catalogue/quote requests share a fixture.
    // No committed changes; prices are the existing foundation seeder's QA schedule.
    $id=980001; $today=now('Asia/Ho_Chi_Minh')->toDateString();
    foreach (['cn_warehouses','vn_warehouses','cross_border_routes','logistics_partners','cross_border_services','partner_service_offerings','shipping_rates'] as $table) {
        if (DB::table($table)->whereIn('id',[$id,$id+1])->exists()) {
            throw new RuntimeException('Reserved QA fixture identifiers are already occupied: '.$table);
        }
    }
    DB::table('cn_warehouses')->insert(['id'=>$id,'code'=>'QA-PRICE-CN','name'=>'Quảng Châu · DEMO QA','status'=>'active']);
    DB::table('vn_warehouses')->insert(['id'=>$id,'code'=>'QA-PRICE-VN','name'=>'Hà Nội · DEMO QA','status'=>'active','address'=>$pickupAddress]);
    DB::table('cross_border_routes')->insert(['id'=>$id,'code'=>'QA-PRICE-QC-HN','name'=>'Quảng Châu → Hà Nội',
        'cn_warehouse_id'=>$id,'vn_warehouse_id'=>$id,'status'=>'active','is_demo'=>true]);
    DB::table('logistics_partners')->insert(['id'=>$id,'code'=>'QA-PRICE-PARTNER','name'=>'DEMO QA','status'=>'active','is_demo'=>true]);
    foreach (['normal'=>[35000,32000,29000], 'fast'=>[55000,50000,46000]] as $code=>$prices) {
        $service=$code==='normal'?$id:$id+1;
        DB::table('cross_border_services')->insert(['id'=>$service,'code'=>'qa-price-'.$code,
            'name'=>$code==='normal'?'Tiêu chuẩn':'Nhanh','eta_min_days'=>$code==='normal'?5:2,
            'eta_max_days'=>$code==='normal'?8:4,'is_active'=>true,'is_demo'=>true,'sort_order'=>$service-$id]);
        DB::table('partner_service_offerings')->insert(['id'=>$service,'partner_id'=>$id,'service_id'=>$service,'route_id'=>$id,'is_active'=>true]);
        DB::table('shipping_rates')->insert(['id'=>$service,'name'=>'[DEMO] QA '.($code==='normal'?'Tiêu chuẩn':'Nhanh'),
            'cross_border_service_id'=>$service,'cross_border_route_id'=>$id,'route_type'=>$code,
            'effective_from'=>$today,'valid_from'=>$today,'valid_to'=>'2099-12-31','status'=>'active','calculation_method'=>'progressive']);
        foreach ([[0.001,5,0.01,5],[5.001,20,5.01,20],[20.001,null,20.01,null]] as $i=>$bounds) {
            DB::table('shipping_rate_details')->insert(['rate_id'=>$service,'shipping_rate_id'=>$service,
                'min_weight'=>$bounds[0],'max_weight'=>$bounds[1],'weight_from'=>$bounds[2],'weight_to'=>$bounds[3],
                'price'=>$prices[$i],'price_per_kg'=>$prices[$i],'price_type'=>'per_kg','sort_order'=>$i+1]);
        }
    }
    // Do not expose other QA fixtures. Their prior state returns on rollback.
    DB::table('partner_service_offerings')->whereNotIn('id',[$id,$id+1])->update(['is_active'=>false]);
    DB::table('exchange_rates')->where('from_currency','CNY')->where('to_currency','VND')->update(['is_active'=>false]);
    DB::table('exchange_rates')->insert(['from_currency'=>'CNY','to_currency'=>'VND','rate'=>'3600.0000',
        'effective_from'=>now()->subMinute(),'is_active'=>true,'updated_at'=>now(),'created_at'=>now()]);
    $request=Illuminate\Http\Request::capture();
    $response=$kernel->handle($request);
    $response->headers->set('X-Pricing-Preview','DEMO-QA-3311');
    $response->send();
    $kernel->terminate($request,$response);
} finally {
    DB::rollBack();
}
