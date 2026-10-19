<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\MessageTemplate;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2026-10-19 (owner request): the Super Admin Template Manager lists QR and Meta templates apart. */
class TemplateManagerEngineSplitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function template(?Account $account, string $code, array $extra = []): MessageTemplate
    {
        return MessageTemplate::create($extra + ['account_id' => $account?->id, 'template_code' => $code, 'title' => $code, 'template_body' => 'Hi {{name}}', 'status' => 'approved']);
    }

    public function test_templates_are_split_into_qr_and_meta(): void
    {
        $qrClient = Account::factory()->create();
        Subscription::factory()->create(['account_id' => $qrClient->id, 'engine_type' => 'qr']);
        $metaClient = Account::factory()->create();
        Subscription::factory()->create(['account_id' => $metaClient->id, 'engine_type' => 'meta']);

        $this->template($qrClient, 'QR_ONE');
        $this->template(null, 'GLOBAL_QR');
        $this->template($metaClient, 'META_BY_PLAN');
        $this->template($qrClient, 'META_NAMED', ['meta_template_name' => 'order_update']);
        $this->template($qrClient, 'META_PENDING', ['status' => 'pending_meta_approval']);

        $admin = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $admin->assignRole('super_admin');

        $codes = fn (string $engine) => collect($this->actingAs($admin)->getJson("/api/message-templates?engine={$engine}")->assertOk()->json('data'))->pluck('template_code')->sort()->values()->all();

        $this->assertSame(['GLOBAL_QR', 'QR_ONE'], $codes('qr'));
        $this->assertSame(['META_BY_PLAN', 'META_NAMED', 'META_PENDING'], $codes('meta'));

        $all = collect($this->actingAs($admin)->getJson('/api/message-templates')->assertOk()->json('data'))->pluck('engine', 'template_code')->all();
        $this->assertSame('qr', $all['QR_ONE']);
        $this->assertSame('meta', $all['META_BY_PLAN']);

        $this->actingAs($admin)->getJson('/api/message-templates?engine=sms')->assertStatus(422);
    }
}
