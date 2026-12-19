<?php
namespace Tests\Feature;

use App\Http\Controllers\ConsignmentOperationsController;
use App\Http\Controllers\CustomerValueAddedController;
use Illuminate\Http\Request;
use Tests\TestCase;

final class ConsignmentVas02RouteScopeTest extends TestCase
{
    public function test_admin_fee_consent_route_requires_staff_and_business_write_guards(): void
    {
        $url='/api/consignment-operations/tasks/1/fee-consent';
        $route=app('router')->getRoutes()->match(Request::create($url,'POST'));
        $this->assertSame(ConsignmentOperationsController::class.'@sendFeeConsent',$route->getActionName());
        foreach(['auth:api','business.writes','throttle:20,1'] as $guard) $this->assertContains($guard,$route->gatherMiddleware());
        $this->postJson($url,['fingerprint'=>str_repeat('a',64)])->assertUnauthorized();
    }

    public function test_customer_fee_consent_route_requires_current_customer_session_and_business_write_guards(): void
    {
        $url='/customer-portal/value-added-tasks/1/fee-consent';
        $route=app('router')->getRoutes()->match(Request::create($url,'POST'));
        $this->assertSame(CustomerValueAddedController::class.'@decideFeeConsent',$route->getActionName());
        foreach(['auth:customer','customer.session.current','business.writes','throttle:20,1'] as $guard) $this->assertContains($guard,$route->gatherMiddleware());
        $this->postJson($url,['token'=>'b56365c1-82b3-4273-8d23-86f9af1a7751','decision'=>'accept'])->assertUnauthorized();
    }
}
