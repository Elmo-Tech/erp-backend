<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Services\AssistantToolService;
use App\Modules\Client\Models\Client;
use App\Modules\Finance\Models\FinanceInvoice;
use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantInvoiceReadToolsTest extends TestCase
{
    use RefreshDatabase;

    private function actor(array $permissions): User
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function invoice(Client $client, array $overrides = []): FinanceInvoice
    {
        return FinanceInvoice::query()->create(array_merge([
            'client_id' => $client->id,
            'invoice_number' => 'INV-'.fake()->unique()->numerify('####'),
            'invoice_type' => 'one_time',
            'issue_date' => '2026-11-01',
            'due_date' => '2026-11-30',
            'subtotal' => 1000,
            'tax_rate' => 14,
            'tax_amount' => 140,
            'discount_amount' => 0,
            'total_amount' => 1140,
            'status' => 'sent',
        ], $overrides));
    }

    private function run_tool(User $user, string $name, array $arguments): array
    {
        $state = ['userText' => ''];

        return app(AssistantToolService::class)->handle($user, $name, $arguments, 'conv', $state);
    }

    public function test_user_with_invoice_permission_reads_minimal_invoice_fields(): void
    {
        $user = $this->actor(['view_invoices', 'view_clients']);
        $client = Client::factory()->create(['display_name' => 'Acme']);
        $invoice = $this->invoice($client, ['invoice_number' => 'INV-1001']);

        $result = $this->run_tool($user, 'get_invoice', ['invoiceId' => $invoice->id]);

        $this->assertSame('INV-1001', $result['invoice']['invoiceNumber']);
        $this->assertSame('1140.00', $result['invoice']['totalAmount']);
        $this->assertSame('Acme', $result['invoice']['clientName']);
        $this->assertArrayNotHasKey('notes', $result['invoice']);
    }

    public function test_user_without_invoice_permission_cannot_read_or_list_invoices(): void
    {
        $user = $this->actor(['view_clients']);
        $client = Client::factory()->create();
        $invoice = $this->invoice($client);

        $list = $this->run_tool($user, 'search_invoices', []);
        $single = $this->run_tool($user, 'get_invoice', ['invoiceId' => $invoice->id]);

        $this->assertSame('not_available', $list['error']['code']);
        $this->assertSame('not_available', $single['error']['code']);
        $this->assertArrayNotHasKey('invoices', $list);
    }

    public function test_list_is_filtered_by_the_same_client_access_rules_as_single_reads(): void
    {
        // Without view_clients the client policy denies every internal client, so no invoice may leak.
        $user = $this->actor(['view_invoices']);
        $client = Client::factory()->create();
        $this->invoice($client, ['invoice_number' => 'INV-HIDDEN']);

        $list = $this->run_tool($user, 'search_invoices', ['query' => 'INV']);
        $single = $this->run_tool($user, 'get_invoice', ['invoiceId' => FinanceInvoice::query()->where('invoice_number', 'INV-HIDDEN')->value('id')]);

        $this->assertSame([], $list['invoices']);
        $this->assertSame('not_available', $single['error']['code']);
    }

    public function test_status_filter_narrows_results(): void
    {
        $user = $this->actor(['view_invoices', 'view_clients']);
        $client = Client::factory()->create();
        $this->invoice($client, ['invoice_number' => 'INV-PAID', 'status' => 'paid']);
        $this->invoice($client, ['invoice_number' => 'INV-OPEN', 'status' => 'sent']);

        $list = $this->run_tool($user, 'search_invoices', ['status' => 'paid']);

        $this->assertSame(['INV-PAID'], array_column($list['invoices'], 'invoiceNumber'));
    }
}
