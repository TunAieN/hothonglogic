<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MajorFrameworkCompatibilityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_login_preserves_existing_hash_when_its_work_factor_differs(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = 'major-'.bin2hex(random_bytes(6));
        $role = Role::create(['key' => $tag, 'name' => $tag, 'permissions' => ['all']]);
        $user = User::create(['name' => $tag, 'email' => $tag.'@example.test', 'password' => 'QA-initial', 'role_id' => $role->id, 'status' => 'active']);
        $original = password_hash('QA-major-preserve', PASSWORD_BCRYPT, ['cost' => 5]);
        DB::table('users')->where('id', $user->id)->update(['password' => $original]);
        $this->assertFalse(config('hashing.rehash_on_login'));
        config(['hashing.bcrypt.rounds' => 6]);
        Auth::forgetGuards();
        $this->assertTrue(Auth::guard('web')->attempt(['email' => $user->email, 'password' => 'QA-major-preserve']));
        $this->assertSame($original, DB::table('users')->where('id', $user->id)->value('password'));
    }

    public function test_existing_rate_policy_keeps_sixty_seconds_with_laravel12_limit(): void
    {
        $captured = [];
        $admission = $this->createMock(\App\Services\RateLimiting\Admission::class);
        $admission->method('admit')->willReturnCallback(function (array $limits) use (&$captured) {
            $captured = $limits;
            return ['allowed' => true, 'limit' => 7, 'remaining' => 6, 'retry_after' => 0, 'reset' => time()+60];
        });
        $this->app->instance(\App\Services\RateLimiting\Admission::class, $admission);
        config(['rate_limiting.enabled' => true, 'rate_limiting.graphql_actor_policy' => false]);
        $limiter = $this->app->make(\Illuminate\Cache\RateLimiter::class);
        $limiter->for('qa-major-window', fn () => \Illuminate\Cache\RateLimiting\Limit::perMinute(7)->by('qa-major'));
        $request = \Illuminate\Http\Request::create('/qa-only', 'GET');
        $adapter = $this->app->make(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $response = $adapter->handle($request, fn () => response('ok'), 'qa-major-window');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(60, $captured[0]['seconds']);
        $this->assertSame(7, $captured[0]['limit']);
    }
}
