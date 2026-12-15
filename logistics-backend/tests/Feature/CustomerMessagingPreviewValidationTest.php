<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Role;
use App\Models\User;
use App\Services\Notifications\NotificationCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CustomerMessagingPreviewValidationTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $recipient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        config(['app.debug' => false, 'lighthouse.debug' => 0]);
        $tag = 'FABFIX-'.bin2hex(random_bytes(5));
        $role = Role::create(['name' => $tag, 'permissions' => ['all']]);
        $actor = User::create(['name' => $tag, 'email' => $tag.'@example.test', 'password' => bcrypt('QA-only'), 'status' => 'active', 'role_id' => $role->id]);
        $this->actingAs($actor, 'api');
        $this->recipient = Customer::create(['phone' => '+84900000001', 'code' => $tag, 'name' => 'QA preview regression', 'status' => 'active']);
    }

    private function draft(array $changes = []): array
    {
        $template = collect(NotificationCatalog::templates())->firstWhere('id', 'vn_warehouse-0');

        return array_replace(['customer_ids' => [$this->recipient->id], 'type' => 'vn_warehouse', 'title' => $template['title'], 'body' => str_replace('\\n', "\n", $template['body']), 'priority' => 'normal', 'context_kind' => 'customers', 'context_id' => $this->recipient->id], $changes);
    }

    private function preview(array $draft)
    {
        return $this->postJson('/graphql', ['query' => 'mutation($input:MessagingInput!){previewCustomerMessage(input:$input){token title body type priority action_url recipients{id code name} context{kind id code}}}', 'variables' => ['input' => $draft]]);
    }

    public function test_exact_main_template_with_missing_detail_returns_safe_graphql_field_validation(): void
    {
        $this->postJson('/graphql', ['query' => 'query {customerMessagingCatalog {types{key label} templates{id type title body}}}'])->assertOk()->assertJsonMissingPath('errors');
        $this->postJson('/graphql', ['query' => 'query($kind:String!,$id:ID!){customerMessagingContext(kind:$kind,id:$id){kind id code customers{id code name}}}', 'variables' => ['kind' => 'customers', 'id' => (string) $this->recipient->id]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.customerMessagingContext.customers.0.id', (string) $this->recipient->id);
        $response = $this->preview($this->draft())->assertOk()->assertJsonPath('errors.0.path.0', 'previewCustomerMessage');
        $message = $response->json('errors.0.extensions.validation.body.0');
        $this->assertIsString($message);
        $this->assertStringContainsString('{{chi_tiet}}', $message);
        $this->assertStringNotContainsString('Internal server error', $response->getContent());
        $this->assertJsonMissingSecrets($response->json('errors.0'));
        $this->assertSame(0, CustomerNotification::where('customer_id', $this->recipient->id)->count());
    }

    public function test_filled_vietnam_warehouse_template_previews_in_customer_context_without_inventing_order(): void
    {
        $draft = $this->draft();
        $draft['body'] = str_replace('{{chi_tiet}}', 'Vui lòng liên hệ nhân viên để xác nhận thông tin kiện hàng.', $draft['body']);
        $this->preview($draft)->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.previewCustomerMessage.body', $draft['body'])->assertJsonPath('data.previewCustomerMessage.context.kind', 'customers')->assertJsonPath('data.previewCustomerMessage.action_url', null)->assertJsonPath('data.previewCustomerMessage.recipients.0.id', (string) $this->recipient->id);
        $this->assertSame(0, CustomerNotification::where('customer_id', $this->recipient->id)->count());
    }

    public function test_html_or_unresolved_custom_variables_are_safe_field_errors_even_with_debug_disabled(): void
    {
        foreach (['<script>private()</script>', '{{order_code}}', '[ORDER_CODE]'] as $body) {
            $r = $this->preview($this->draft(['body' => $body]))->assertOk();
            $this->assertIsArray($r->json('errors.0.extensions.validation.body'));
            $this->assertJsonMissingSecrets($r->json('errors.0'));
        }
    }

    private function assertJsonMissingSecrets(array $error): void
    {
        $this->assertArrayNotHasKey('debugMessage', $error['extensions'] ?? []);
        $this->assertArrayNotHasKey('trace', $error['extensions'] ?? []);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($error, JSON_THROW_ON_ERROR));
    }
}
