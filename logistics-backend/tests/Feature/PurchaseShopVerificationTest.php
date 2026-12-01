<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Orders\PurchaseShopIdentity;
use App\Services\Orders\PurchaseShopVerification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PurchaseShopVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);
        Schema::create('orders', fn(Blueprint $t)=>$t->id());
        Schema::create('order_items', function(Blueprint $t){$t->id();$t->unsignedBigInteger('order_id');foreach(['shop_id','shop_name','seller','product_link'] as $field)$t->string($field)->nullable();});
        Schema::create('china_purchase_evidence',fn(Blueprint $t)=>$t->id());
        Schema::create('taobao_purchase_orders',function(Blueprint $t){$t->id();$t->unsignedBigInteger('china_shipping_voucher_id')->nullable();});
        DB::table('orders')->insert([['id'=>1],['id'=>2]]);
        DB::table('order_items')->insert([
            ['id'=>1,'order_id'=>1,'shop_id'=>'123','shop_name'=>'Shop A','seller'=>null,'product_link'=>'https://item.taobao.com/item.htm?id=111'],
            ['id'=>2,'order_id'=>1,'shop_id'=>'123','shop_name'=>'Shop A','seller'=>null,'product_link'=>'https://item.taobao.com/item.htm?id=222'],
            ['id'=>3,'order_id'=>1,'shop_id'=>null,'shop_name'=>'亨迅纸品企业店4.3好评率62%平均20小时发货平均4小时退款','seller'=>null,'product_link'=>'https://item.taobao.com/item.htm?id=333&skuId=123'],
            ['id'=>4,'order_id'=>1,'shop_id'=>'456','shop_name'=>'Shop B','seller'=>null,'product_link'=>'https://item.taobao.com/item.htm?id=444'],
            ['id'=>5,'order_id'=>2,'shop_id'=>'123','shop_name'=>'Shop A','seller'=>null,'product_link'=>'https://item.taobao.com/item.htm?id=555'],
        ]);
        $user=new User(['status'=>'active']);$user->id=7;$user->setRelation('role',new Role(['key'=>'qa','permissions'=>['orders.update']]));
        $this->actingAs($user,'api');
    }

    public function test_verifies_same_shop_using_saved_source_without_writing_any_purchase_or_source(): void
    {
        $before=DB::table('order_items')->get()->toJson();
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[1,2],'shop_url'=>'https://shop123.taobao.com/'])
            ->assertOk()->assertJsonPath('verified',true)->assertJsonPath('shop_id','123')->assertJsonPath('platform','taobao');
        $this->assertSame($before,DB::table('order_items')->get()->toJson());$this->assertSame(0,DB::table('taobao_purchase_orders')->count());
    }

    public function test_claimed_url_cannot_verify_a_name_only_source_or_its_product_sku_id(): void
    {
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[3],'shop_url'=>'https://shop123.taobao.com/'])
            ->assertOk()->assertJsonPath('verified',false)->assertJsonPath('status','missing_source_identity')
            ->assertJsonPath('items.0.shop_id',null)->assertJsonPath('items.0.shop_name','亨迅纸品企业店');
    }

    public function test_rejects_foreign_shop_and_candidate_url_mismatch(): void
    {
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[1,4]])->assertOk()->assertJsonPath('verified',false)->assertJsonPath('status','shop_mismatch');
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[1],'shop_url'=>'https://shop999.taobao.com/'])->assertOk()->assertJsonPath('verified',false)->assertJsonPath('status','candidate_mismatch');
    }

    public function test_requires_owned_item_ids_and_update_permission(): void
    {
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[5]])->assertUnprocessable();
        $user=new User(['status'=>'active']);$user->id=8;$user->setRelation('role',new Role(['key'=>'readonly','permissions'=>['orders.read']]));$this->actingAs($user,'api');
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[1]])->assertForbidden();
    }

    public function test_future_source_attributes_keep_shop_url_and_clean_name_without_guessing_ids(): void
    {
        $fields=PurchaseShopIdentity::sourceAttributes(['product_url'=>'https://item.taobao.com/item.htm?id=987&skuId=654','seller_url'=>'https://shop123.taobao.com/?tracking=abc','shop_name'=>'亨迅纸品企业店4.3好评率62%平均20小时发货平均4小时退款']);
        $this->assertSame(['seller'=>'https://shop123.taobao.com/','shop_id'=>'123','shop_name'=>'亨迅纸品企业店'],$fields);
        foreach(['https://item.taobao.com/item.htm?id=123','https://shop123.taobao.com.evil.test/','https://vendor.1688.com/','http://127.0.0.1/'] as $url){
            $this->assertNull(PurchaseShopIdentity::sourceAttributes(['product_url'=>'https://item.taobao.com/item.htm?id=987','seller_url'=>$url,'seller'=>'Same name'])['shop_id']);
        }
        $this->assertSame('3.5旗舰店',PurchaseShopIdentity::cleanName('3.5旗舰店'));
        $this->assertNull(PurchaseShopIdentity::sourceAttributes(['product_url'=>'https://item.taobao.com/item.htm?id=987','shop_name'=>'Same name'])['shop_id']);
    }

    public function test_recognized_1688_shop_url_uses_existing_backend_identity_rules(): void
    {
        $source=(object)['id'=>1,'shop_id'=>null,'shop_name'=>'Shop A','seller'=>'https://vendor.1688.com/page/offerlist.htm','product_link'=>'https://detail.1688.com/offer/987.html'];
        $result=(new PurchaseShopVerification)->check([$source],'https://vendor.1688.com/');
        $this->assertTrue($result['verified']);$this->assertSame('url:vendor.1688.com',$result['shop_id']);
    }
    public function test_exact_world_taobao_urls_normalize_to_one_shop_only_when_linked_to_saved_sources(): void
    {
        $urls=[
            'https://shop229132718.world.taobao.com/category.htm?spm=pc_detail.30350276.shop_block.dshopinfo.3964113dkCZvoc&topIds=891431366210',
            'https://shop229132718.world.taobao.com/category.htm?spm=pc_detail.30350276.shop_block.dshopinfo.32cb7dd6jWaV7N&topIds=1000990203581',
        ];
        $sources=[];
        foreach($urls as $index=>$url){
            $productId=['891431366210','1000990203581'][$index];
            $productUrl='https://item.taobao.com/item.htm?id='.$productId;
            $attributes=PurchaseShopIdentity::sourceAttributes(['product_url'=>$productUrl,'seller_url'=>$url,'shop_name'=>'亨迅纸品企业店']);
            $this->assertSame('229132718',$attributes['shop_id']);
            $this->assertSame('https://shop229132718.world.taobao.com/',$attributes['seller']);
            // Each URL belongs to its own source snapshot, never a global candidate override.
            $sources[]=(object)['id'=>$index+1,'shop_id'=>null,'seller'=>$url,'shop_name'=>'亨迅纸品企业店','product_link'=>$productUrl];
            DB::table('order_items')->where('id',$index+1)->update(['shop_id'=>null,'seller'=>$url,'shop_name'=>'亨迅纸品企业店','product_link'=>$productUrl]);
        }
        $before=DB::table('order_items')->get()->toJson();
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[1,2],'shop_url'=>$urls[1]])
            ->assertOk()->assertJsonPath('verified',true)->assertJsonPath('shop_id','229132718')
            ->assertJsonPath('items.0.shop_url','https://shop229132718.world.taobao.com/')
            ->assertJsonPath('items.1.shop_url','https://shop229132718.world.taobao.com/');
        $this->assertSame($before,DB::table('order_items')->get()->toJson());
        $this->assertSame(0,DB::table('taobao_purchase_orders')->count());
        $this->postJson('/api/orders/1/china-purchases/verify-shop',['item_ids'=>[3],'shop_url'=>$urls[0]])
            ->assertOk()->assertJsonPath('verified',false)->assertJsonPath('status','missing_source_identity');
        $sources[1]->seller=str_replace('shop229132718.','shop229132719.',$urls[1]);
        $mismatch=(new PurchaseShopVerification)->check($sources);
        $this->assertFalse($mismatch['verified']);$this->assertSame('shop_mismatch',$mismatch['status']);
        foreach(['https://shop229132718.world.taobao.com.evil.test/','https://world.taobao.com/category.htm?shop_id=229132718','https://item.taobao.com/item.htm?id=229132718'] as $untrusted){
            $this->assertNull(PurchaseShopIdentity::sourceUrl($untrusted,$sources[0]->product_link));
        }
    }

}
