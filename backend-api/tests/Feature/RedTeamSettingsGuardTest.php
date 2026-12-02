<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-02 red-team: platform settings could be saved "on" with nothing to work with (a payment gateway with no
 * keys, a social sign-in app with no id, SMTP with no port, Meta embedded signup with no configuration ID); every
 * client then hit a failure. Each now refuses with a 422 naming the missing field, and still saves when complete.
 */
class RedTeamSettingsGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->super = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $this->super->assignRole('super_admin');
    }

    public function test_a_payment_gateway_cannot_be_switched_on_without_its_keys(): void
    {
        $this->actingAs($this->super)->postJson('/api/admin/billing/gateway-settings/razorpay', ['is_enabled' => true, 'mode' => 'test'])
            ->assertStatus(422)->assertJsonValidationErrors(['test_key_id', 'test_key_secret']);
        $this->actingAs($this->super)->postJson('/api/admin/billing/gateway-settings/razorpay', ['is_enabled' => true, 'mode' => 'test', 'test_key_id' => 'rzp_test_x', 'test_key_secret' => 'sec'])
            ->assertOk();
        // Switching to live without live keys is refused too.
        $this->actingAs($this->super)->postJson('/api/admin/billing/gateway-settings/razorpay', ['mode' => 'live'])
            ->assertStatus(422)->assertJsonValidationErrors(['live_key_id', 'live_key_secret']);
        // Off: anything goes.
        $this->actingAs($this->super)->postJson('/api/admin/billing/gateway-settings/stripe', ['is_enabled' => false])->assertOk();
    }

    public function test_a_social_provider_cannot_be_switched_on_without_its_app(): void
    {
        $this->actingAs($this->super)->postJson('/api/admin/social/provider-configs/meta', ['is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['client_id', 'client_secret']);
        $this->actingAs($this->super)->postJson('/api/admin/social/provider-configs/meta', ['is_active' => true, 'client_id' => '123', 'client_secret' => 'abc'])
            ->assertOk();
    }

    public function test_smtp_needs_a_port_and_sender_with_its_host(): void
    {
        $this->actingAs($this->super)->putJson('/api/admin/billing/mail-settings', ['host' => 'smtp.example.test'])
            ->assertStatus(422)->assertJsonValidationErrors(['port', 'from_address']);
        $this->actingAs($this->super)->putJson('/api/admin/billing/mail-settings', ['host' => 'smtp.example.test', 'port' => 587, 'from_address' => 'no-reply@example.test'])
            ->assertOk();
    }

    public function test_embedded_signup_without_its_configuration_id_is_not_ready(): void
    {
        // Choosing embedded mode first is allowed (MetaLoginConnectTest), but it is reported as not ready and
        // clients are not offered the platform signup until the configuration ID is saved.
        $this->actingAs($this->super)->putJson('/api/admin/meta-whatsapp-signup', ['mode' => 'embedded', 'config_id' => ''])
            ->assertOk()->assertJsonPath('ready', false);
        $this->assertNull(\App\Http\Controllers\Api\MetaConfigController::platformApp());
        $this->actingAs($this->super)->putJson('/api/admin/meta-whatsapp-signup', ['mode' => 'embedded', 'config_id' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors('config_id');
    }
}
