<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Services\Orders\OrderPlatformFilter;
use Tests\TestCase;

class OrderPlatformFilterTest extends TestCase
{
    public function test_url_classification_does_not_trust_product_titles_or_embedded_urls(): void
    {
        foreach (['1688', 'tmall', 'taobao'] as $platform) {
            $this->assertSame($platform, OrderPlatformFilter::fromUrl("https://detail.{$platform}.com/offer/1.html"));
        }
        foreach (['https://1688.com.evil.test/', 'https://evil.test/?next=https://1688.com', 'https://user@1688.com/', 'javascript:alert(1)', null] as $url) {
            $this->assertNull(OrderPlatformFilter::fromUrl($url));
        }
    }

    public function test_mixed_filter_retains_the_outer_owner_scope_and_uses_bound_host_patterns(): void
    {
        $query = OrderPlatformFilter::apply(Order::query()->where('customer_id', 5), 'mixed');
        $this->assertStringContainsString('`customer_id` = ? and (', $query->toSql());
        $this->assertStringContainsString('REGEXP ?', $query->toSql());
        $this->assertSame(5, $query->getBindings()[0]);
        $this->assertCount(7, $query->getBindings());
    }
}
