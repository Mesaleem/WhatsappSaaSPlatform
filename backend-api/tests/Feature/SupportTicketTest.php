<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\InAppNotification;
use App\Models\MailLog;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Customer support (owner request 2026-10-18): a complaint raised from the website chatbot or the
 * dashboard reaches every Super Admin (email + in-app), the customer gets a complaint ID, follows
 * it by ID + email (website) or on Help & Support, and both sides reply.
 */
class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->superAdmin = User::factory()->create(['account_id' => null, 'is_active' => true, 'email' => 'boss@waphub.test']);
        $this->superAdmin->assignRole('super_admin');
    }

    private function client(): User
    {
        $account = Account::factory()->create(['account_type' => 'client']);
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function raise(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/public/support-tickets', $overrides + [
            'name' => 'Priya', 'email' => 'Priya@Example.com', 'phone' => '+91 98765 43210', 'category' => 'whatsapp',
            'subject' => 'Messages not delivered', 'description' => 'Since this morning my messages show a clock.',
        ]);
    }

    public function test_a_website_visitor_raises_a_complaint_and_support_is_told(): void
    {
        $code = $this->raise()->assertCreated()->json('data.code');

        $this->assertMatchesRegularExpression('/^WH-[A-HJ-NP-Z2-9]{6}$/', $code);
        $ticket = SupportTicket::where('code', $code)->firstOrFail();
        $this->assertSame('open', $ticket->status);
        $this->assertSame('priya@example.com', $ticket->email);
        $this->assertSame('website_chat', $ticket->source);

        $this->assertTrue(MailLog::where('template_slug', 'support.ticket_received')->where('recipient_email', 'priya@example.com')->exists(), 'the customer gets the complaint ID');
        $this->assertTrue(MailLog::where('template_slug', 'support.ticket_admin')->where('recipient_email', 'boss@waphub.test')->exists(), 'every Super Admin is emailed');
        $this->assertSame(1, InAppNotification::where('user_id', $this->superAdmin->id)->where('title', 'like', "New complaint {$code}%")->count());
    }

    public function test_the_form_is_validated_and_the_honeypot_refused(): void
    {
        $this->raise(['category' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->raise(['description' => 'short'])->assertStatus(422)->assertJsonValidationErrors('description');
        $this->raise(['website' => 'http://spam.example'])->assertStatus(422);
        $this->assertSame(0, SupportTicket::count());
    }

    public function test_tracking_needs_the_complaint_id_and_the_email(): void
    {
        $code = $this->raise()->json('data.code');

        $this->postJson('/api/public/support-tickets/track', ['code' => strtolower($code), 'email' => 'PRIYA@example.com'])
            ->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('data.status', 'open')
            ->assertJsonMissingPath('data.account_id');
        $this->postJson('/api/public/support-tickets/track', ['code' => $code, 'email' => 'someone@else.com'])->assertNotFound();
        $this->postJson('/api/public/support-tickets/track', ['code' => 'WH-AAAAAA', 'email' => 'priya@example.com'])->assertNotFound();
    }

    public function test_support_replies_the_customer_sees_it_and_answers_back(): void
    {
        $code = $this->raise()->json('data.code');
        $id = SupportTicket::where('code', $code)->value('id');

        $this->actingAs($this->superAdmin)->postJson("/api/admin/support-tickets/{$id}/replies", ['body' => 'Please reconnect your number and try again.'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->assertTrue(MailLog::where('template_slug', 'support.ticket_reply')->where('recipient_email', 'priya@example.com')->exists());

        $this->app['auth']->forgetGuards();
        $track = $this->postJson('/api/public/support-tickets/track', ['code' => $code, 'email' => 'priya@example.com'])->assertOk();
        $this->assertSame('Support team', $track->json('data.replies.0.author_name'));

        // The customer's answer puts it back in front of support.
        $this->postJson('/api/public/support-tickets/reply', ['code' => $code, 'email' => 'priya@example.com', 'body' => 'Still not working.'])->assertOk();
        $this->assertSame('open', SupportTicket::find($id)->status);
        $this->assertTrue(MailLog::where('template_slug', 'support.ticket_customer_reply')->exists());

        // Closed: no more replies, the customer is told to raise a new one.
        $this->actingAs($this->superAdmin)->patchJson("/api/admin/support-tickets/{$id}", ['status' => 'closed'])->assertOk();
        $this->assertNotNull(SupportTicket::find($id)->resolved_at);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/public/support-tickets/reply', ['code' => $code, 'email' => 'priya@example.com', 'body' => 'Hello?'])->assertStatus(422);
    }

    public function test_a_signed_in_user_raises_and_follows_complaints_of_their_own_account_only(): void
    {
        $user = $this->client();
        $code = $this->actingAs($user)->postJson('/api/support/tickets', ['category' => 'billing', 'subject' => 'Invoice amount', 'description' => 'The invoice shows the wrong amount.'])
            ->assertCreated()->json('data.code');

        $ticket = SupportTicket::where('code', $code)->firstOrFail();
        $this->assertSame($user->account_id, $ticket->account_id);
        $this->assertSame('dashboard', $ticket->source);
        $this->assertSame(strtolower($user->email), $ticket->email);

        $this->actingAs($user)->getJson('/api/support/tickets')->assertOk()->assertJsonPath('data.0.code', $code);
        $this->actingAs($user)->postJson("/api/support/tickets/{$code}/replies", ['body' => 'Any update?'])->assertOk();

        $other = $this->client();
        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->getJson('/api/support/tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson("/api/support/tickets/{$code}")->assertNotFound();
    }

    public function test_only_the_super_admin_works_the_queue_and_sees_what_is_waiting(): void
    {
        $this->raise();
        $this->raise(['subject' => 'Second one']);
        $user = $this->client();

        $this->actingAs($user)->getJson('/api/admin/support-tickets')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->superAdmin)->getJson('/api/admin/support-tickets/summary')
            ->assertOk()->assertJsonPath('counts.open', 2)->assertJsonPath('counts.pending', 2)->assertJsonCount(2, 'waiting');
        $this->actingAs($this->superAdmin)->getJson('/api/admin/support-tickets?q=Second')->assertOk()->assertJsonPath('total', 1);
    }
}
