<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaignDraft;
use App\Models\Capability;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-12-13 (owner request): the paid-ad launch form saved as a draft and launched later.
 */
class AdCampaignDraftTest extends TestCase
{
    use RefreshDatabase;

    private bool $metaRejects = false;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        Http::fake(function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $n = ++$this->seq;
            if ($this->metaRejects && str_ends_with($path, '/campaigns')) {
                return Http::response(['error' => ['message' => 'Invalid parameter', 'type' => 'OAuthException', 'code' => 100, 'error_user_msg' => 'Locations overlap.']], 400);
            }

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                (bool) preg_match('#/act_\d+$#', $path) => Http::response(['account_status' => 1, 'currency' => 'INR', 'spend_cap' => '0', 'amount_spent' => '0']),
                default => Http::response(['success' => true]),
            };
        });
    }

    private function tenant(): Account
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach (['ads', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        foreach (['meta_ad_account' => 'act_'.$account->id.'00', 'facebook_page' => 'page-'.$account->id] as $type => $id) {
            SocialAccount::create(['account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type, 'provider_id' => $id, 'name' => $type,
                'access_token' => 'EAA-token', 'health_status' => SocialAccount::HEALTH_CONNECTED]);
        }

        return $account->fresh();
    }

    private function user(Account $account, string $role = 'social_marketer'): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function launchPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'campaign_name' => 'Diwali', 'objective' => 'LEAD_GENERATION', 'daily_budget' => 500,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 45],
            'creative' => ['image_url' => null, 'headline' => 'Hi', 'primary_text' => 'Buy', 'link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '777000111'],
        ], $overrides);
    }

    public function test_a_draft_is_saved_listed_updated_and_deleted(): void
    {
        $account = $this->tenant();
        $user = $this->user($account);
        $form = ['campaign_name' => 'Sai Crest', 'objective' => 'LEAD_GENERATION', 'locations' => [['key' => '1', 'type' => 'city', 'name' => 'Panvel']]];

        $id = $this->actingAs($user)->postJson('/api/social/ads/drafts', ['name' => 'Sai Crest', 'form' => $form])
            ->assertCreated()->assertJsonPath('data.name', 'Sai Crest')->assertJsonPath('data.form.locations.0.name', 'Panvel')
            ->json('data.id');

        $this->assertSame($user->id, AdCampaignDraft::find($id)->created_by_user_id);

        $this->getJson('/api/social/ads/drafts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.form');
        $this->getJson("/api/social/ads/drafts/{$id}")->assertOk()->assertJsonPath('data.form.locations.0.name', 'Panvel');

        $this->putJson("/api/social/ads/drafts/{$id}", ['name' => '', 'form' => ['campaign_name' => '']])
            ->assertOk()->assertJsonPath('data.name', 'Untitled draft')->assertJsonPath('data.form.campaign_name', null); // empty strings arrive as null (ConvertEmptyStringsToNull); the form restores its defaults

        $this->deleteJson("/api/social/ads/drafts/{$id}")->assertOk();
        $this->assertDatabaseCount('ad_campaign_drafts', 0);
    }

    public function test_a_draft_needs_a_form_and_stays_within_the_size_and_count_limits(): void
    {
        $account = $this->tenant();
        $user = $this->user($account);

        $this->actingAs($user)->postJson('/api/social/ads/drafts', ['name' => 'x'])->assertStatus(422)->assertJsonValidationErrors('form');
        $this->postJson('/api/social/ads/drafts', ['form' => ['primary_text' => str_repeat('a', AdCampaignDraft::MAX_FORM_BYTES)]])
            ->assertStatus(422)->assertJsonValidationErrors('form');

        for ($i = 0; $i < AdCampaignDraft::MAX_PER_ACCOUNT; $i++) {
            AdCampaignDraft::create(['account_id' => $account->id, 'name' => "D{$i}", 'form' => ['a' => 1]]);
        }
        $this->postJson('/api/social/ads/drafts', ['form' => ['a' => 1]])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_another_accounts_draft_is_not_visible_or_changeable(): void
    {
        $mine = $this->tenant();
        $other = $this->tenant();
        $theirs = AdCampaignDraft::create(['account_id' => $other->id, 'name' => 'Theirs', 'form' => ['a' => 1]]);

        $this->actingAs($this->user($mine));
        $this->getJson('/api/social/ads/drafts')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/social/ads/drafts/{$theirs->id}", ['form' => ['a' => 2]])->assertNotFound();
        $this->deleteJson("/api/social/ads/drafts/{$theirs->id}")->assertNotFound();
        $this->assertSame(['a' => 1], $theirs->fresh()->form);
    }

    public function test_drafts_need_the_launch_permission(): void
    {
        $account = $this->tenant();
        $viewer = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);

        $this->actingAs($viewer)->getJson('/api/social/ads/drafts')->assertForbidden();
        $this->postJson('/api/social/ads/drafts', ['form' => ['a' => 1]])->assertForbidden();
    }

    public function test_a_successful_launch_from_a_draft_deletes_it(): void
    {
        $account = $this->tenant();
        $draft = AdCampaignDraft::create(['account_id' => $account->id, 'name' => 'Diwali', 'form' => ['a' => 1]]);

        $this->actingAs($this->user($account))
            ->postJson('/api/social/ads/launch', $this->launchPayload(['draft_id' => $draft->id]))
            ->assertCreated();

        $this->assertNull($draft->fresh());
    }

    public function test_a_failed_launch_keeps_the_draft_with_the_reason(): void
    {
        $account = $this->tenant();
        $draft = AdCampaignDraft::create(['account_id' => $account->id, 'name' => 'Diwali', 'form' => ['a' => 1]]);
        $user = $this->user($account);

        // Our own check: a start time in the past.
        $this->actingAs($user)
            ->postJson('/api/social/ads/launch', $this->launchPayload(['draft_id' => $draft->id, 'start_time' => now()->subHour()->toIso8601String()]))
            ->assertStatus(422);
        $this->assertNotNull($draft->fresh()->last_error);
        $this->assertNotNull($draft->fresh()->last_error_at);

        // Meta refuses the launch.
        $this->metaRejects = true;
        $this->postJson('/api/social/ads/launch', $this->launchPayload(['draft_id' => $draft->id]))->assertStatus(422);
        $this->assertNotNull($draft->fresh(), 'the draft is kept to fix and launch again');
    }

    public function test_launching_with_another_accounts_draft_id_does_not_touch_it(): void
    {
        $mine = $this->tenant();
        $other = $this->tenant();
        $theirs = AdCampaignDraft::create(['account_id' => $other->id, 'name' => 'Theirs', 'form' => ['a' => 1]]);

        $this->actingAs($this->user($mine))
            ->postJson('/api/social/ads/launch', $this->launchPayload(['draft_id' => $theirs->id]))
            ->assertCreated();

        $this->assertNotNull($theirs->fresh());
    }
}
