<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\ModuleAddonOffer;
use App\Models\ModuleAddonRequest;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An add-on request can be cancelled or edited (units) until it is paid: by the client's own
 * users, by its agent and by the Super Admin. Its unpaid invoice is closed with it.
 */
class ModuleAddonCancelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    /** @return array{0: Account, 1: User} */
    private function client(?Account $agent = null): array
    {
        $account = Account::factory()->create(array_filter(['agent_id' => $agent?->id, 'allowed_modules' => ['dashboard']]));
        Subscription::factory()->for($account)->create(['engine_type' => 'qr']);
        $user = User::factory()->create(['account_id' => $account->id]);
        $user->assignRole('admin');

        return [$account, $user];
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['account_id' => null]);
        $user->assignRole('super_admin');

        return $user;
    }

    /** @return array{0: Account, 1: User} */
    private function agent(): array
    {
        $account = Account::factory()->create(['account_type' => 'agent']);
        $user = User::factory()->create(['account_id' => $account->id]);
        $user->assignRole('agent');

        return [$account, $user];
    }

    private function requestFor(User $user): int
    {
        return $this->actingAs($user)->postJson('/api/module-addons/request', ['module' => 'contact_groups', 'units' => 3])
            ->assertCreated()->json('data.id');
    }

    private function approve(int $id): void
    {
        $this->actingAs($this->superAdmin())->postJson("/api/admin/module-addons/{$id}/approve")->assertOk();
    }

    public function test_the_client_cancels_its_own_request_waiting_for_approval(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);

        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', ModuleAddonRequest::CANCELLED);

        // A new request is possible again.
        $this->requestFor($user);
    }

    public function test_cancelling_an_invoiced_request_closes_its_unpaid_invoice(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->approve($id);
        $invoiceId = ModuleAddonRequest::find($id)->invoice_id;

        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")->assertOk();

        $this->assertSame('failed', Invoice::find($invoiceId)->status);
        $this->assertSame(ModuleAddonRequest::CANCELLED, ModuleAddonRequest::find($id)->status);
    }

    public function test_a_paid_request_cannot_be_cancelled(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->approve($id);
        $this->actingAs($this->superAdmin())->postJson("/api/admin/module-addons/{$id}/record-payment", [
            'amount' => (float) ModuleAddonRequest::find($id)->invoice->total_amount,
            'method' => 'bank_transfer',
            'transaction_id' => 'TXN-'.uniqid(),
            'paid_on' => now()->toDateString(),
        ])->assertOk();

        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")->assertStatus(409);
        $this->actingAs($this->superAdmin())->postJson("/api/admin/module-addons/{$id}/cancel")->assertStatus(409);
        $this->assertSame(ModuleAddonRequest::PAID, ModuleAddonRequest::find($id)->status);
    }

    public function test_the_super_admin_cancels_any_unpaid_request_and_the_client_is_told(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->approve($id);

        $this->actingAs($this->superAdmin())->postJson("/api/admin/module-addons/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', ModuleAddonRequest::CANCELLED);

        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $user->id, 'title' => 'Add-on request cancelled']);
    }

    public function test_an_agent_cancels_its_own_clients_request_but_not_another_agents(): void
    {
        [$agentAccount, $agent] = $this->agent();
        [, $mine] = $this->client($agentAccount);
        [$otherAgentAccount] = $this->agent();
        [, $theirs] = $this->client($otherAgentAccount);
        $myId = $this->requestFor($mine);
        $theirId = $this->requestFor($theirs);

        $this->actingAs($agent)->postJson("/api/admin/module-addons/{$theirId}/cancel")->assertStatus(403);
        $this->actingAs($agent)->postJson("/api/admin/module-addons/{$myId}/cancel")->assertOk();
    }

    public function test_a_client_cannot_cancel_another_accounts_request(): void
    {
        [, $owner] = $this->client();
        [, $stranger] = $this->client();
        $id = $this->requestFor($owner);

        $this->actingAs($stranger)->postJson("/api/module-addons/{$id}/cancel")->assertNotFound();
        $this->actingAs($stranger)->postJson("/api/admin/module-addons/{$id}/cancel")->assertForbidden();
        $this->assertSame(ModuleAddonRequest::REQUESTED, ModuleAddonRequest::find($id)->status);
    }

    public function test_a_cancelled_request_cannot_be_approved_or_cancelled_again(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")->assertOk();

        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")->assertStatus(409);
        $this->actingAs($this->superAdmin())->postJson("/api/admin/module-addons/{$id}/approve")->assertStatus(409);
    }

    public function test_the_client_edits_the_units_of_a_request_waiting_for_approval(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);

        $this->actingAs($user)->patchJson("/api/module-addons/{$id}", ['units' => 8])
            ->assertOk()->assertJsonPath('data.status', ModuleAddonRequest::REQUESTED);

        $this->assertSame(8, (int) ModuleAddonRequest::find($id)->units);
    }

    public function test_a_client_edit_after_invoicing_closes_the_invoice_and_needs_approval_again(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->approve($id);
        $oldInvoice = ModuleAddonRequest::find($id)->invoice_id;

        $this->actingAs($user)->patchJson("/api/module-addons/{$id}", ['units' => 8])
            ->assertOk()->assertJsonPath('data.status', ModuleAddonRequest::REQUESTED);

        $row = ModuleAddonRequest::find($id);
        $this->assertNull($row->invoice_id);
        $this->assertSame('failed', Invoice::find($oldInvoice)->status);

        // Approving again invoices the new quantity.
        $this->approve($id);
        $this->assertNotSame($oldInvoice, ModuleAddonRequest::find($id)->invoice_id);
    }

    public function test_an_admin_edit_after_invoicing_issues_a_new_invoice_at_the_new_price(): void
    {
        [, $user] = $this->client();
        $id = $this->requestFor($user);
        $this->approve($id);
        $old = ModuleAddonRequest::find($id)->invoice;

        $this->actingAs($this->superAdmin())->patchJson("/api/admin/module-addons/{$id}", ['units' => 8])
            ->assertOk()->assertJsonPath('data.status', ModuleAddonRequest::INVOICED);

        $row = ModuleAddonRequest::find($id);
        $this->assertNotSame($old->id, $row->invoice_id);
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertSame('pending', $row->invoice->status);
        $this->assertSame(8, (int) $row->units);
    }

    public function test_a_paid_or_cancelled_request_cannot_be_edited_and_strangers_are_refused(): void
    {
        [, $user] = $this->client();
        [, $stranger] = $this->client();
        $id = $this->requestFor($user);

        $this->actingAs($stranger)->patchJson("/api/module-addons/{$id}", ['units' => 8])->assertNotFound();
        $this->actingAs($stranger)->patchJson("/api/admin/module-addons/{$id}", ['units' => 8])->assertForbidden();

        $this->actingAs($user)->postJson("/api/module-addons/{$id}/cancel")->assertOk();
        $this->actingAs($user)->patchJson("/api/module-addons/{$id}", ['units' => 8])->assertStatus(409);
    }
}
