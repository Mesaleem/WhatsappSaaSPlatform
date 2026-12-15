<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaign;
use App\Models\AdCampaignDraft;
use App\Models\Capability;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-12-13 red-team pass (owner request) over the work of the day: launch-form drafts, the ad account /
 * Facebook Page pickers, times sent with an offset, and Meta's user-facing rejection text.
 *
 * @group redteam
 */
class AdDraftsPickersRedTeamTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{0: int, 1: array<string, mixed>}> */
    private array $meta = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        Http::fake(function (HttpRequest $request) {
            $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            foreach ($this->meta as $pattern => [$status, $body]) {
                if (preg_match($pattern, $key)) {
                    return Http::response($body, $status);
                }
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $n = ++$this->seq;

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                str_ends_with($path, '/leadgen_forms'), str_ends_with($path, '/adspixels') => Http::response(['data' => []]),
                (bool) preg_match('#/act_[\w-]+$#', $path) => Http::response(['account_status' => 1, 'currency' => 'INR', 'spend_cap' => '0', 'amount_spent' => '0']),
                default => Http::response(['success' => true]),
            };
        });
    }

    /** @return array{0: Account, 1: array<string, SocialAccount>} */
    private function tenant(): array
    {
        $account = Account::factory()->create(['allow_facebook' => true, 'allow_instagram' => true]);
        Subscription::factory()->create(['account_id' => $account->id]);
        foreach (['ads', 'social'] as $slug) {
            AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => Capability::where('slug', $slug)->value('id')], ['source' => 'manual_grant']);
        }
        $assets = [];
        foreach (['ad1' => 'meta_ad_account', 'ad2' => 'meta_ad_account', 'page1' => 'facebook_page', 'page2' => 'facebook_page'] as $key => $type) {
            $assets[$key] = SocialAccount::create([
                'account_id' => $account->id, 'provider' => 'meta', 'asset_type' => $type,
                'provider_id' => ($type === 'meta_ad_account' ? 'act_' : 'PG-').strtoupper($key).'-'.$account->id,
                'name' => $key, 'access_token' => 'EAA-secret-of-'.$account->id, 'health_status' => SocialAccount::HEALTH_CONNECTED,
            ]);
        }

        return [$account->fresh(), $assets];
    }

    private function user(Account $account): User
    {
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('social_marketer');

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'campaign_name' => 'Sai Crest', 'objective' => 'LEAD_GENERATION', 'daily_budget' => 99,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 25, 'age_max' => 50],
            'creative' => ['image_url' => null, 'headline' => 'Hi', 'primary_text' => 'Buy', 'link_url' => 'https://property.example.test/sai-crest', 'lead_gen_form_id' => '555'],
        ], $overrides);
    }

    /** Every Graph call made so far, as "METHOD path?query" plus its bearer token. */
    private function graphCalls(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => [
            'call' => $pair[0]->method().' '.$pair[0]->url(),
            'token' => $pair[0]->header('Authorization')[0] ?? '',
        ])->all();
    }

    private function metaWrites(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST')->count();
    }

    // ------------------------------------------------------------------ drafts

    public function test_a_draft_cannot_be_planted_in_another_account_through_the_body_or_query(): void
    {
        [$mine] = $this->tenant();
        [$victim] = $this->tenant();

        $user = $this->user($mine);
        $id = $this->actingAs($user)
            ->postJson('/api/social/ads/drafts?account_id='.$victim->id, ['account_id' => $victim->id, 'created_by_user_id' => 1, 'name' => 'x', 'form' => ['a' => 1]])
            ->assertCreated()->json('data.id');

        $draft = AdCampaignDraft::find($id);
        $this->assertSame($mine->id, $draft->account_id);
        $this->assertSame($user->id, $draft->created_by_user_id, 'the author is the signed-in user, never the body');
        $this->assertSame(0, AdCampaignDraft::where('account_id', $victim->id)->count());
    }

    public function test_malformed_draft_input_is_a_422_or_404_never_a_server_error(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));

        $this->postJson('/api/social/ads/drafts', ['form' => 'not-an-object'])->assertStatus(422);
        $this->postJson('/api/social/ads/drafts', ['form' => ['a' => 1], 'name' => str_repeat('n', 256)])->assertStatus(422);
        $this->postJson('/api/social/ads/drafts', ['form' => ['a' => 1], 'name' => ['array']])->assertStatus(422);

        // JSON nested deeper than the decoder allows arrives as no body at all.
        $deep = str_repeat('{"a":', 700).'1'.str_repeat('}', 700);
        $this->call('POST', '/api/social/ads/drafts', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"form":'.$deep.'}')
            ->assertStatus(422);

        // Multi-byte text right at the size limit counts bytes, not characters.
        $this->postJson('/api/social/ads/drafts', ['form' => ['t' => str_repeat('₹', 22000)]])->assertStatus(422);

        $this->getJson('/api/social/ads/drafts/abc')->assertNotFound();
        $this->putJson('/api/social/ads/drafts/9999999999999999999', ['form' => ['a' => 1]])->assertNotFound();
        $this->deleteJson('/api/social/ads/drafts/-1')->assertNotFound();
    }

    public function test_html_in_a_draft_is_stored_as_text_and_returned_as_json(): void
    {
        [$account] = $this->tenant();
        $evil = '<img src=x onerror=alert(1)>';

        $id = $this->actingAs($this->user($account))->postJson('/api/social/ads/drafts', ['name' => $evil, 'form' => ['headline' => $evil]])
            ->assertCreated()->assertHeader('Content-Type', 'application/json')->json('data.id');

        $this->getJson("/api/social/ads/drafts/{$id}")->assertOk()->assertJsonPath('data.name', $evil)->assertJsonPath('data.form.headline', $evil);
    }

    public function test_the_draft_id_on_launch_cannot_be_abused(): void
    {
        [$account] = $this->tenant();
        [$other] = $this->tenant();
        $theirs = AdCampaignDraft::create(['account_id' => $other->id, 'name' => 'Theirs', 'form' => ['a' => 1]]);
        $this->actingAs($this->user($account));

        $this->postJson('/api/social/ads/launch', $this->payload(['draft_id' => 'abc']))->assertStatus(422);
        $this->postJson('/api/social/ads/launch', $this->payload(['draft_id' => ['1']]))->assertStatus(422);

        // A failed launch naming another client's draft never writes its error onto that draft.
        $this->postJson('/api/social/ads/launch', $this->payload(['draft_id' => $theirs->id, 'start_time' => now()->subDay()->toIso8601String()]))->assertStatus(422);
        $this->assertNull($theirs->fresh()->last_error);
        $this->assertSame(0, $this->metaWrites());
    }

    public function test_a_draft_deleted_while_its_launch_runs_does_not_break_the_launch(): void
    {
        [$account] = $this->tenant();
        $draft = AdCampaignDraft::create(['account_id' => $account->id, 'name' => 'Diwali', 'form' => ['a' => 1]]);
        $draft->delete(); // e.g. deleted in another tab just before Launch was clicked

        $this->actingAs($this->user($account))->postJson('/api/social/ads/launch', $this->payload(['draft_id' => $draft->id]))->assertCreated();
        $this->assertSame(1, AdCampaign::count());
    }

    // ------------------------------------------------------------------ pickers

    public function test_an_asset_of_the_wrong_type_cannot_be_chosen(): void
    {
        [$account, $assets] = $this->tenant();
        $this->actingAs($this->user($account));

        $this->postJson('/api/social/ads/launch', $this->payload(['ad_account_id' => $assets['page1']->id]))
            ->assertStatus(422)->assertJsonPath('message', 'The chosen ad account is not connected to this client any more. Choose another one.');
        $this->postJson('/api/social/ads/launch', $this->payload(['facebook_page_id' => $assets['ad1']->id]))
            ->assertStatus(422)->assertJsonPath('message', 'The chosen Facebook Page is not connected to this client any more. Choose another one.');

        $this->assertSame(0, $this->metaWrites());
        $this->assertSame(0, AdCampaign::count());
    }

    public function test_malformed_asset_ids_are_422_not_server_errors(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));

        foreach (['abc', -5, 0, '1 OR 1=1', ['1'], 1.5] as $bad) {
            $this->postJson('/api/social/ads/launch', $this->payload(['ad_account_id' => $bad]))->assertStatus(422);
            $this->postJson('/api/social/ads/reach-estimate', ['targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 30], 'facebook_page_id' => $bad])->assertStatus(422);
        }
        $this->getJson('/api/social/ads/account?ad_account_id=abc')->assertStatus(422);
        $this->getJson('/api/social/ads/pixels?ad_account_id=1%20OR%201=1')->assertStatus(422);
        $this->getJson('/api/social/ads/lead-forms?facebook_page_id[]=1')->assertStatus(422);
        $this->assertSame(0, $this->metaWrites());
    }

    public function test_another_clients_ids_never_reach_meta_with_their_token(): void
    {
        [$account] = $this->tenant();
        [$victim, $theirs] = $this->tenant();
        $this->actingAs($this->user($account));

        $this->getJson('/api/social/ads/account?ad_account_id='.$theirs['ad2']->id)->assertStatus(422);
        $this->getJson('/api/social/ads/pixels?ad_account_id='.$theirs['ad2']->id)->assertStatus(422);
        $this->getJson('/api/social/ads/lead-forms?facebook_page_id='.$theirs['page2']->id)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/social/ads/reach-estimate', [
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 30],
            'ad_account_id' => $theirs['ad2']->id, 'facebook_page_id' => $theirs['page2']->id,
        ])->assertStatus(422);
        $this->postJson('/api/social/ads/launch', $this->payload(['ad_account_id' => $theirs['ad2']->id, 'facebook_page_id' => $theirs['page2']->id]))->assertStatus(422);

        foreach ($this->graphCalls() as $call) {
            $this->assertStringNotContainsString('-'.$victim->id, $call['call'], 'no Graph call for the victim\'s assets');
            $this->assertStringNotContainsString('EAA-secret-of-'.$victim->id, $call['token'], 'never the victim\'s token');
        }
        $this->assertSame(0, AdCampaign::count());
    }

    public function test_the_assets_list_never_shows_tokens_or_another_clients_assets(): void
    {
        [$account] = $this->tenant();
        [$other] = $this->tenant();

        $response = $this->actingAs($this->user($account))->getJson('/api/social/ads/assets?account_id='.$other->id)->assertOk();

        $this->assertStringNotContainsString('EAA-secret', $response->getContent());
        $this->assertStringNotContainsString('-'.$other->id.'"', $response->getContent());
        $response->assertJsonCount(2, 'data.ad_accounts')->assertJsonCount(2, 'data.pages');
    }

    public function test_a_chosen_dead_ad_account_is_refused_and_never_swapped_for_a_live_one(): void
    {
        [$account, $assets] = $this->tenant();
        $assets['ad2']->update(['health_status' => 'expired', 'token_expires_at' => now()->subDay()]);

        $this->actingAs($this->user($account))
            ->postJson('/api/social/ads/launch', $this->payload(['ad_account_id' => $assets['ad2']->id]))
            ->assertStatus(409);

        $this->assertSame(0, $this->metaWrites());
        $this->assertSame(0, AdCampaign::count());
    }

    public function test_drafts_and_assets_need_the_launch_permission(): void
    {
        [$account] = $this->tenant();
        $viewer = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $viewer->givePermissionTo('social_ads.view');
        $draft = AdCampaignDraft::create(['account_id' => $account->id, 'name' => 'x', 'form' => ['a' => 1]]);
        $this->actingAs($viewer);

        $this->getJson('/api/social/ads/drafts')->assertForbidden();
        $this->getJson("/api/social/ads/drafts/{$draft->id}")->assertForbidden();
        $this->deleteJson("/api/social/ads/drafts/{$draft->id}")->assertForbidden();
        $this->getJson('/api/social/ads/assets')->assertForbidden();
        $this->assertNotNull($draft->fresh());
    }

    // ------------------------------------------------------------------ times with an offset

    public function test_odd_offsets_are_the_same_moment_and_cannot_hide_a_past_start(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));
        $future = now('UTC')->addHours(3)->startOfMinute();

        $id = $this->postJson('/api/social/ads/launch', $this->payload(['start_time' => $future->copy()->setTimezone('-12:00')->format('Y-m-d\TH:i:sP')]))
            ->assertCreated()->json('data.id');
        $this->assertTrue(AdCampaign::find($id)->start_time->equalTo($future));

        // One hour ago, written in +14:00 so its wall-clock reads like a time later today.
        $past = now('UTC')->subHour()->setTimezone('+14:00')->format('Y-m-d\TH:i:sP');
        $this->postJson('/api/social/ads/launch', $this->payload(['start_time' => $past]))->assertStatus(422)->assertJsonValidationErrors('start_time');

        // A daily budget's "> 24 h" rule compares moments, not wall-clocks in two zones.
        $start = now('UTC')->addHour()->startOfMinute();
        $end = $start->copy()->addHours(20)->setTimezone('+14:00'); // looks a day later on the clock
        $this->postJson('/api/social/ads/launch', $this->payload(['start_time' => $start->format('Y-m-d\TH:i:sP'), 'end_time' => $end->format('Y-m-d\TH:i:sP')]))
            ->assertStatus(422)->assertJsonValidationErrors('end_time');

        $this->postJson('/api/social/ads/launch', $this->payload(['start_time' => '2026-12-14T12:00:00+99:00']))->assertStatus(422);
    }

    // ------------------------------------------------------------------ Meta's user text

    public function test_metas_user_text_is_stripped_bounded_and_a_strange_shape_never_breaks_the_answer(): void
    {
        [$account] = $this->tenant();
        $this->actingAs($this->user($account));

        $this->meta['#/campaigns$#'] = [400, ['error' => [
            'message' => 'Invalid parameter fbtrace_id=SECRET-TRACE', 'code' => 100,
            'error_user_title' => '<script>alert(1)</script>Bad',
            'error_user_msg' => '<b>'.str_repeat('Long reason ', 600).'</b>',
        ]]];
        $message = $this->postJson('/api/social/ads/launch', $this->payload())->assertStatus(422)->json('message');
        $this->assertStringNotContainsString('<', $message);
        $this->assertStringNotContainsString('fbtrace', $message);
        $this->assertLessThanOrEqual(450, mb_strlen($message));
        $this->assertLessThanOrEqual(255, mb_strlen((string) AdCampaign::latest('id')->first()->last_provider_error));

        // Non-string fields: the technical message is shown as before (no crash, no array-to-string).
        $this->meta['#/campaigns$#'] = [400, ['error' => ['message' => 'Invalid parameter', 'code' => 100, 'error_user_title' => ['x'], 'error_user_msg' => 12345]]];
        $this->postJson('/api/social/ads/launch', $this->payload())->assertStatus(422)->assertJsonPath('message', 'Invalid parameter');
    }
}
