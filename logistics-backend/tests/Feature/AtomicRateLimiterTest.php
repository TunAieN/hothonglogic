<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class AtomicRateLimiterTest extends TestCase
{
    use DatabaseTransactions;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();$this->assertApprovedMysqlTestConnection();
        $this->directory = storage_path('framework/testing/atomic-'.bin2hex(random_bytes(10)));
        config(['rate_limiting.enabled' => true, 'rate_limiting.graphql_actor_policy' => true,
            'rate_limiting.path' => $this->directory, 'rate_limiting.policy_version' => 'feature-test',
            'rate_limiting.graphql_aggregate_ip_limit' => 600, 'rate_limiting.graphql_preauth_ip_limit' => 1200]);
        // This existing suite remains the isolated FILE candidate regression, not Redis evidence.
        $this->app->bind(\App\Services\RateLimiting\Admission::class,
            fn ($app) => $app->make(\App\Services\RateLimiting\AtomicAdmission::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    private function actor(array $permissions = ['all']): User
    {
        $tag = 'limiter-'.Str::random(12);$role = Role::create(['key' => $tag, 'name' => $tag, 'permissions' => $permissions]);
        return User::create(['name' => $tag, 'email' => $tag.'@example.test', 'password' => 'unused-qa-password', 'role_id' => $role->id, 'status' => 'active']);
    }

    private function gql(?string $token = null, string $query = 'query{me{id role{key permissions}}}', array $headers = [], string $ip = '127.0.0.1', ?string $operationName = null)
    {
        Auth::forgetGuards();Auth::shouldUse('web');$this->flushHeaders();$this->withServerVariables(['REMOTE_ADDR' => $ip]);
        return $this->postJson('/graphql', ['query' => $query, 'operationName' => $operationName], ($token ? ['Authorization' => 'Bearer '.$token] : []) + $headers);
    }

    public function test_actor_a_exhaustion_does_not_spend_actor_b_or_anonymous_budget(): void
    {
        $a = $this->actor();$b = $this->actor(['orders.read']);$ta = $a->createToken('qa')->plainTextToken;$tb = $b->createToken('qa')->plainTextToken;
        for ($i = 0; $i < 60; $i++) $this->gql($ta)->assertOk()->assertJsonPath('data.me.id', (string) $a->id);
        $this->gql($ta)->assertStatus(429)->assertHeader('Retry-After');
        $this->gql($tb)->assertOk()->assertJsonPath('data.me.id', (string) $b->id)->assertHeader('X-RateLimit-Remaining', '59');
        $this->gql(null, 'query{__typename}')->assertOk()->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_same_actor_tokens_ips_and_qa_context_share_one_budget(): void
    {
        $a = $this->actor();$one = $a->createToken('qa-one')->plainTextToken;$two = $a->createToken('qa-two')->plainTextToken;
        $this->gql($one)->assertHeader('X-RateLimit-Remaining', '59');
        $this->gql($two, headers: ['X-Support-QA-Context' => 'accounting', 'X-Actor-Id' => '9999'])->assertHeader('X-RateLimit-Remaining', '58')->assertJsonPath('data.me.id', (string) $a->id);
        $this->gql($two, ip: '192.0.2.9')->assertHeader('X-RateLimit-Remaining', '57');
    }

    public function test_invalid_expired_revoked_tokens_and_spoofed_ip_never_get_actor_quota(): void
    {
        $a = $this->actor();$expired = $a->createToken('expired', ['*'], now()->subMinute())->plainTextToken;
        $revoked = $a->createToken('revoked');$revokedToken = $revoked->plainTextToken;$revoked->accessToken->delete();
        foreach (['999999999|invalid', $expired, $revokedToken] as $i => $token) {
            $this->gql($token, headers: ['X-Forwarded-For' => '198.51.100.77'])->assertOk()->assertJsonPath('errors.0.message', 'Unauthenticated.')->assertHeader('X-RateLimit-Remaining', (string) (59 - $i));
        }
        $valid = $a->createToken('valid')->plainTextToken;$this->gql($valid)->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_aggregate_cap_and_pre_auth_protection_remain_enforced(): void
    {
        config(['rate_limiting.graphql_aggregate_ip_limit' => 120, 'rate_limiting.graphql_preauth_ip_limit' => 121]);
        $actors = [$this->actor(), $this->actor(), $this->actor()];$tokens = array_map(fn ($actor) => $actor->createToken('qa')->plainTextToken, $actors);
        for ($i = 0; $i < 120; $i++) $this->gql($tokens[$i % 2])->assertOk();
        $this->gql($tokens[2])->assertStatus(429)->assertHeader('X-RateLimit-Limit', '120');
        $this->gql($tokens[2])->assertStatus(429)->assertHeader('X-RateLimit-Limit', '121');
    }

    public function test_query_mutation_alias_fragment_operation_name_and_batch_envelopes_are_charged_once(): void
    {
        $actor = $this->actor();$token = $actor->createToken('qa')->plainTextToken;
        $this->gql($token, 'query A{a:me{...I} b:me{...I}} fragment I on User{id}')->assertOk()->assertHeader('X-RateLimit-Remaining', '59');
        $this->gql($token, 'query A{me{id}} query B{me{id}}', operationName: 'B')->assertOk()->assertHeader('X-RateLimit-Remaining', '58');
        Auth::forgetGuards();Auth::shouldUse('web');$this->flushHeaders();
        $this->postJson('/graphql', [['query' => 'query{me{id}}'], ['query' => 'query{me{id}}']], ['Authorization' => 'Bearer '.$token])->assertOk()->assertHeader('X-RateLimit-Remaining', '57');
        $this->gql($token, 'mutation{logout}')->assertOk()->assertHeader('X-RateLimit-Remaining', '56');
        $this->gql($token)->assertJsonPath('errors.0.message', 'Unauthenticated.')->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_permission_denial_is_not_removed_by_resolving_the_actor_early(): void
    {
        $actor = $this->actor([]);$token = $actor->createToken('qa')->plainTextToken;
        $this->gql($token, 'query{customers(first:1,page:1){data{id}}}')->assertOk()->assertJsonStructure(['errors'])->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_disabled_flag_retains_original_ip_budget_and_does_not_create_candidate_state(): void
    {
        config(['rate_limiting.enabled' => false]);$a = $this->actor();$b = $this->actor();$ta = $a->createToken('qa')->plainTextToken;$tb = $b->createToken('qa')->plainTextToken;
        for ($i = 0; $i < 60; $i++) $this->gql($ta)->assertOk();
        $this->gql($tb)->assertStatus(429);$this->assertDirectoryDoesNotExist($this->directory);
    }

    public function test_missing_opt_in_aggregate_policy_fails_closed_instead_of_selecting_a_production_default(): void
    {
        config(['rate_limiting.graphql_aggregate_ip_limit' => null]);
        $this->gql()->assertStatus(503)->assertJsonPath('code', 'RATE_LIMITER_UNAVAILABLE')->assertJsonStructure(['correlation_id']);
    }

    public function test_login_ip_budget_cannot_be_bypassed_with_bearer_alias_batch_or_operation_name(): void
    {
        $actor = $this->actor();$token = $actor->createToken('qa')->plainTextToken;
        for ($i = 0; $i < 60; $i++) $this->gql(null, 'query{__typename}')->assertOk();
        $document = 'query A{me{id}} mutation B{alias:login(email:"unused@example.test",password:"unused"){access_token}}';
        $this->gql($token, $document, operationName: 'A')->assertOk()->assertJsonPath('data.me.id', (string) $actor->id);
        $this->gql($token, $document, operationName: 'B')->assertStatus(429);
        Auth::forgetGuards();Auth::shouldUse('web');$this->flushHeaders();
        $this->postJson('/graphql', [['query' => 'query{me{id}}'], ['query' => 'query{me{id}}']], ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->gql($token)->assertOk();
    }

    public function test_customer_login_still_has_five_failed_attempts_per_email_and_ip(): void
    {
        $email = 'atomic-missing-'.Str::random(12).'@example.test';
        for ($i = 0; $i < 5; $i++) $this->postJson('/customer-auth/login', ['email' => $email, 'password' => 'invalid'])->assertStatus(422)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/customer-auth/login', ['email' => $email, 'password' => 'invalid'])->assertStatus(429)->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/customer-auth/login', ['email' => $email, 'password' => 'invalid'])->assertStatus(422);
    }
}
