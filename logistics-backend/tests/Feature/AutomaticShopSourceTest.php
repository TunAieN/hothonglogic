<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Services\Orders\AutomaticShopSource;
use App\Services\Orders\PurchaseShopIdentity;
use App\Services\Orders\ShopSourceSnapshot;
use App\Services\Products\ProductMetadataService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AutomaticShopSourceTest extends TestCase
{
    private function item(?string $shopId=null): OrderItem
    {
        $item=new OrderItem(['product_link'=>'https://item.taobao.com/item.htm?id=891431366210','shop_id'=>$shopId,'shop_name'=>'亨迅纸品企业店','seller'=>null,'note'=>'Human note']);$item->id=1782;return $item;
    }
    private function resolver(): AutomaticShopSource
    {
        $store=Cache::store('array');Cache::shouldReceive('store')->with('array')->andReturn($store);Cache::shouldReceive('store')->with('file')->andReturn($store);
        return new AutomaticShopSource(new ProductMetadataService(fn()=>['93.184.216.34']));
    }
    private function profile(): array
    {
        return ShopSourceSnapshot::fromInput(['product_url'=>'https://item.taobao.com/item.htm?id=891431366210','seller_url'=>'https://shop229132718.world.taobao.com/category.htm?topIds=891431366210','shop_name'=>'亨迅纸品企业店','shop_source'=>['platform'=>'taobao','product_id'=>'891431366210','product_url'=>'https://item.taobao.com/item.htm?id=891431366210','seller_id'=>'2214077963099','collection_source'=>'customer_extension','collected_at'=>'2026-12-01T00:00:00Z']]);
    }
    public function test_signed_snapshot_preserves_provenance_without_exposing_it_as_human_note(): void
    {
        $profile=$this->profile();$item=$this->item('229132718');$item->seller=$profile['shop_url'];$item->note=ShopSourceSnapshot::append('Human note',$profile);
        $this->assertSame('Human note',$item->note);$this->assertSame('2214077963099',$item->shop_source['seller_id']);$this->assertSame('229132718',PurchaseShopIdentity::shop($item));
        $item->note='Updated human note';$this->assertSame('Updated human note',$item->note);$this->assertSame('229132718',$item->shop_source['shop_id']);
        $item->shop_id='different';$this->assertNull(PurchaseShopIdentity::shop($item));
        $item->shop_id='229132718';$item->product_link='https://item.taobao.com/item.htm?id=999';$this->assertNull(PurchaseShopIdentity::shop($item));$this->assertSame('conflict',$item->shop_source['verification_status']);
    }
    public function test_wrong_product_or_claimed_shop_id_cannot_override_source_binding(): void
    {
        foreach([
            ['product_url'=>'https://item.taobao.com/item.htm?id=999','shop_url'=>'https://shop229132718.world.taobao.com/'],
            ['product_url'=>'https://item.taobao.com/item.htm?id=891431366210','shop_url'=>'https://shop229132718.world.taobao.com/','shop_id'=>'999'],
        ] as $bad){
            try{ShopSourceSnapshot::fromInput(['product_url'=>'https://item.taobao.com/item.htm?id=891431366210','shop_source'=>$bad]);$this->fail('Forged source accepted');}
            catch(HttpException $error){$this->assertSame(422,$error->getStatusCode());}
        }
        $note=ShopSourceSnapshot::append('Text',$this->profile());$note=substr($note,0,-3).'aa]';$this->assertNull(ShopSourceSnapshot::read($note,'https://item.taobao.com/item.htm?id=891431366210'));
    }
    public function test_known_shop_does_not_fetch_or_create_any_card(): void
    {
        Http::fake();$result=$this->resolver()->resolve([$this->item('229132718')]);
        $this->assertSame('identified',$result['items'][0]['shop_sync_status']);Http::assertNothingSent();
    }
    public function test_old_product_url_is_automatically_read_but_source_write_requires_approval(): void
    {
        Http::fake(['*'=>Http::response('<title>Product</title><script type="application/ld+json">{"@type":"Product","url":"https://item.taobao.com/item.htm?id=891431366210","offers":{"seller":{"name":"Shop A","url":"https://shop229132718.world.taobao.com/"}}}</script>',200,['Content-Type'=>'text/html'])]);
        $item=$this->item();$before=$item->getAttributes();$result=$this->resolver()->resolve([$item]);
        $this->assertSame('approval_required',$result['items'][0]['shop_sync_status']);$this->assertNull($result['items'][0]['shop_id']);$this->assertSame('229132718',$result['items'][0]['proposed_shop_source']['shop_id']);$this->assertSame($before,$item->getAttributes());Http::assertSentCount(1);
    }
    public function test_login_and_unrelated_product_data_remain_unverified(): void
    {
        foreach(['<title>登录 CAPTCHA</title>','<title>Product</title><script type="application/ld+json">{"@type":"Product","url":"https://item.taobao.com/item.htm?id=999","offers":{"seller":{"url":"https://shop999.taobao.com/"}}}</script>'] as $html){
            Http::fake(['*'=>Http::response($html,200,['Content-Type'=>'text/html'])]);$result=$this->resolver()->resolve([$this->item()],true);$this->assertSame('unavailable',$result['items'][0]['shop_sync_status']);$this->assertSame('Chưa lấy được thông tin shop từ nguồn sản phẩm.',$result['items'][0]['shop_sync_message']);
        }
    }
    public function test_extension_resync_is_product_bound_and_never_auto_writes_old_source(): void
    {
        Http::fake();$profile=$this->profile();$result=$this->resolver()->resolve([$this->item()],false,['1782'=>$profile]);
        $this->assertSame('approval_required',$result['items'][0]['shop_sync_status']);$this->assertNull($result['items'][0]['shop_id']);Http::assertNothingSent();
        $profile['product_url']='https://item.taobao.com/item.htm?id=999';
        $this->expectException(HttpException::class);$this->resolver()->resolve([$this->item()],false,['1782'=>$profile]);
    }
    public function test_public_dom_shop_link_has_a_separate_1688_identity_and_no_seller_id_alias(): void
    {
        $service=new ProductMetadataService(fn()=>['93.184.216.34']);
        $result=$service->parseHtml('<title>Product</title><a href="https://vendor.1688.com/page/offerlist.htm"><span class="shopName">Vendor</span></a>','https://detail.1688.com/offer/123.html');
        $this->assertSame('url:vendor.1688.com',$result['shop_source']['shop_id']);$this->assertSame('1688',$result['shop_source']['platform']);
        $this->assertNull($result['shop_source']['seller_id']);
    }
}
