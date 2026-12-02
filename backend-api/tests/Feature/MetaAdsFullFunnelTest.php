<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountEntitlement;
use App\Models\AdCampaign;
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
 * 2026-12-02 (owner: "A to Z like Facebook shows"): the ad launcher covers what Facebook Ads Manager asks for —
 * objectives incl. Sales (pixel + event) and Awareness, a website for Traffic / Sales, pincode / locality
 * locations, job-title / employer / interest targeting picked from Meta's search, more placements, video ads,
 * and the estimated daily reach and results for the budget.
 */
class MetaAdsFullFunnelTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> response body per "METHOD path-regex" */
    private array $graph = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);

        Http::fake(function (HttpRequest $request) {
            $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            foreach ($this->graph as $pattern => $body) {
                if (preg_match($pattern, $key)) {
                    return Http::response($body, 200);
                }
            }
            $n = ++$this->seq;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/campaigns') => Http::response(['id' => "CMP-{$n}"]),
                str_ends_with($path, '/adsets') => Http::response(['id' => "SET-{$n}"]),
                str_ends_with($path, '/advideos') => Http::response(['id' => "VID-{$n}"]),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => "CR-{$n}"]),
                str_ends_with($path, '/ads') => Http::response(['id' => "AD-{$n}"]),
                default => Http::response(['success' => true]),
            };
        });
    }

    private function tenantUser(): User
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
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('social_marketer');

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'campaign_name' => 'Diwali', 'objective' => 'TRAFFIC', 'daily_budget' => 500,
            'targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 45],
            'creative' => ['image_url' => 'https://cdn.example.test/a.jpg', 'headline' => 'Hi', 'primary_text' => 'Visit us', 'link_url' => 'https://shop.example.test/diwali'],
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function posted(string $suffix): array
    {
        $req = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $suffix));
        $this->assertNotNull($req, "nothing POSTed to {$suffix}");
        $data = $req->data();
        foreach ($data as $k => $v) {
            if (is_string($v) && in_array($v[0] ?? '', ['{', '['], true)) {
                $data[$k] = json_decode($v, true);
            }
        }

        return $data;
    }

    public function test_a_traffic_ad_needs_a_website_and_sends_people_there(): void
    {
        $user = $this->tenantUser();
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['creative' => ['link_url' => null]]))
            ->assertStatus(422)->assertJsonValidationErrors('creative.link_url');

        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload())->assertCreated();
        $this->assertSame('WEBSITE', $this->posted('/adsets')['destination_type']);
        $this->assertSame('https://shop.example.test/diwali', $this->posted('/adcreatives')['object_story_spec']['link_data']['link']);
    }

    public function test_a_sales_ad_optimises_for_the_chosen_pixel_event(): void
    {
        $user = $this->tenantUser();
        $this->graph['#^GET /v19\.0/act_\d+/adspixels$#'] = ['data' => [['id' => '5550001', 'name' => 'Shop pixel', 'last_fired_time' => '2026-12-01T10:00:00+0000']]];
        $this->actingAs($user)->getJson('/api/social/ads/pixels')->assertOk()->assertJsonPath('data.0.id', '5550001')->assertJsonPath('data.0.name', 'Shop pixel');

        $sales = $this->payload(['objective' => 'SALES', 'creative' => ['call_to_action' => 'SHOP_NOW']]);
        $this->actingAs($user)->postJson('/api/social/ads/launch', $sales)->assertStatus(422)->assertJsonValidationErrors(['pixel_id', 'conversion_event']);

        $this->actingAs($user)->postJson('/api/social/ads/launch', $sales + ['pixel_id' => '5550001', 'conversion_event' => 'PURCHASE'])->assertCreated();
        $this->assertSame('OUTCOME_SALES', $this->posted('/campaigns')['objective']);
        $adset = $this->posted('/adsets');
        $this->assertSame('OFFSITE_CONVERSIONS', $adset['optimization_goal']);
        $this->assertSame(['pixel_id' => '5550001', 'custom_event_type' => 'PURCHASE'], $adset['promoted_object']);
        $this->assertSame('5550001', AdCampaign::firstOrFail()->launch_spec['pixel_id']);
    }

    public function test_awareness_ad_optimises_for_reach(): void
    {
        $user = $this->tenantUser();
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['objective' => 'AWARENESS', 'creative' => ['link_url' => null, 'call_to_action' => 'LEARN_MORE']]))->assertCreated();
        $this->assertSame('OUTCOME_AWARENESS', $this->posted('/campaigns')['objective']);
        $this->assertSame('REACH', $this->posted('/adsets')['optimization_goal']);
    }

    public function test_pincodes_localities_jobs_and_interests_are_targeted_exactly(): void
    {
        $user = $this->tenantUser();
        $this->graph['#^GET /v19\.0/search$#'] = ['data' => [
            ['id' => '1001', 'name' => 'Software Engineer', 'audience_size_lower_bound' => 1000, 'audience_size_upper_bound' => 2000],
        ]];
        $this->actingAs($user)->getJson('/api/social/ads/targeting-search?category=work_positions&q=Softw')->assertOk()
            ->assertJsonPath('data.0', ['id' => '1001', 'name' => 'Software Engineer', 'audience_lower' => 1000, 'audience_upper' => 2000, 'path' => null]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'type=adworkposition'));
        $this->actingAs($user)->getJson('/api/social/ads/targeting-search?category=bogus&q=Softw')->assertStatus(422);

        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['targeting_specs' => [
            'countries' => [],
            'locations' => [
                ['key' => 'IN:400001', 'type' => 'zip', 'name' => '400001'],
                ['key' => '1234567', 'type' => 'neighborhood', 'name' => 'Andheri West'],
            ],
            'gender' => 'female',
            'detailed' => [
                'work_positions' => [['id' => '1001', 'name' => 'Software Engineer']],
                'interests' => [['id' => '6003', 'name' => 'Real estate']],
            ],
        ]]))->assertCreated();

        $targeting = $this->posted('/adsets')['targeting'];
        $this->assertSame([['key' => 'IN:400001']], $targeting['geo_locations']['zips']);
        $this->assertSame([['key' => '1234567']], $targeting['geo_locations']['neighborhoods']);
        $this->assertSame([2], $targeting['genders']);
        $this->assertSame([['id' => '1001', 'name' => 'Software Engineer']], $targeting['flexible_spec'][0]['work_positions']);
        $this->assertSame([['id' => '6003', 'name' => 'Real estate']], $targeting['flexible_spec'][0]['interests']);

        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['targeting_specs' => ['detailed' => ['work_positions' => [['id' => 'abc']]]]]))
            ->assertStatus(422)->assertJsonValidationErrors('targeting_specs.detailed.work_positions.0.id');
    }

    public function test_more_placements_are_sent_on_their_platforms(): void
    {
        $user = $this->tenantUser();
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['placements' => ['facebook_marketplace', 'instagram_explore', 'audience_network']]))->assertCreated();
        $targeting = $this->posted('/adsets')['targeting'];
        $this->assertEqualsCanonicalizing(['facebook', 'instagram', 'audience_network'], $targeting['publisher_platforms']);
        $this->assertSame(['marketplace'], $targeting['facebook_positions']);
        $this->assertSame(['explore'], $targeting['instagram_positions']);
        $this->assertSame(['classic'], $targeting['audience_network_positions']);
    }

    public function test_a_video_ad_uploads_the_video_and_uses_its_cover(): void
    {
        $user = $this->tenantUser();
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload([
            'creative' => ['image_url' => 'https://cdn.example.test/cover.jpg', 'video_url' => 'https://cdn.example.test/ad.mp4'],
        ]))->assertCreated();

        $this->assertSame('https://cdn.example.test/ad.mp4', $this->posted('/advideos')['file_url']);
        $video = $this->posted('/adcreatives')['object_story_spec']['video_data'];
        $this->assertStringStartsWith('VID-', $video['video_id']);
        $this->assertSame('https://cdn.example.test/cover.jpg', $video['image_url']);
        $this->assertSame(['type' => 'LEARN_MORE', 'value' => ['link' => 'https://shop.example.test/diwali']], $video['call_to_action']);
    }

    public function test_a_video_without_a_cover_uses_metas_thumbnail_or_asks_for_one(): void
    {
        $user = $this->tenantUser();
        $this->graph['#^GET /v19\.0/VID-\d+$#'] = ['picture' => 'https://scontent.example.test/thumb.jpg'];
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['creative' => ['image_url' => 'https://cdn.example.test/ad.mp4']]))->assertCreated();
        $this->assertSame('https://scontent.example.test/thumb.jpg', $this->posted('/adcreatives')['object_story_spec']['video_data']['image_url']);
    }

    public function test_the_estimate_gives_daily_reach_and_results_for_the_budget(): void
    {
        $user = $this->tenantUser();
        $this->graph['#^GET /v19\.0/act_\d+/reachestimate$#'] = ['data' => ['users_lower_bound' => 900000, 'users_upper_bound' => 1100000]];
        $this->graph['#^GET /v19\.0/act_\d+$#'] = ['currency' => 'INR', 'account_status' => 1];
        $this->graph['#^GET /v19\.0/act_\d+/delivery_estimate$#'] = ['data' => [['daily_outcomes_curve' => [
            ['spend' => 0, 'reach' => 0, 'actions' => 0],
            ['spend' => 40000, 'reach' => 4000, 'actions' => 20],   // ₹400
            ['spend' => 60000, 'reach' => 5000, 'actions' => 30],   // ₹600
        ]]]];

        $body = ['targeting_specs' => ['countries' => ['IN'], 'age_min' => 18, 'age_max' => 45], 'objective' => 'TRAFFIC', 'daily_budget' => 500];
        $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', $body)->assertOk()
            ->assertJsonPath('data.users_lower_bound', 900000)
            ->assertJsonPath('data.daily.daily_reach', 4500)   // halfway between ₹400 and ₹600
            ->assertJsonPath('data.daily.daily_results', 25)
            ->assertJsonPath('data.daily.result_label', 'website visits (link clicks)');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'delivery_estimate') && str_contains($r->url(), 'optimization_goal=LINK_CLICKS'));

        // Without an objective and budget the answer keeps its old shape.
        unset($body['objective'], $body['daily_budget']);
        $this->actingAs($user)->postJson('/api/social/ads/reach-estimate', $body)->assertOk()->assertExactJson(['data' => ['users_lower_bound' => 900000, 'users_upper_bound' => 1100000]]);
    }

    public function test_location_search_works_without_an_ad_account_using_the_page_or_the_platform_app(): void
    {
        $user = $this->tenantUser();
        $this->graph['#^GET /v19\.0/search$#'] = ['data' => [['key' => '1234567', 'type' => 'neighborhood', 'name' => 'Vikhroli', 'region' => 'Maharashtra', 'country_code' => 'IN', 'country_name' => 'India']]];
        SocialAccount::where('account_id', $user->account_id)->where('asset_type', 'meta_ad_account')->delete();
        SocialAccount::where('account_id', $user->account_id)->where('asset_type', 'facebook_page')->firstOrFail()->update(['access_token' => 'PAGE-token']);

        $this->actingAs($user)->getJson('/api/social/ads/locations?q=vikhroli')->assertOk()->assertJsonPath('data.0.name', 'Vikhroli');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/search') && $r->hasHeader('Authorization', 'Bearer PAGE-token'));

        // No client connection at all: the platform's own Meta app token searches.
        SocialAccount::where('account_id', $user->account_id)->delete();
        \App\Models\SocialProviderConfig::updateOrCreate(['provider' => 'meta'], ['client_id' => '111', 'client_secret' => 'sec', 'is_active' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($user)->getJson('/api/social/ads/locations?q=vikhroli')->assertOk()->assertJsonPath('data.0.name', 'Vikhroli');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/search') && $r->hasHeader('Authorization', 'Bearer 111|sec'));

        // Nothing at all: a clear message, not "No Meta Ad Account".
        \App\Models\SocialProviderConfig::where('provider', 'meta')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($user)->getJson('/api/social/ads/locations?q=vikhroli')->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'connect your Meta (Facebook) account') && str_contains($m, 'radius'));
    }

    public function test_a_km_radius_around_an_area_or_a_typed_address_is_sent_to_meta(): void
    {
        $user = $this->tenantUser();
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['targeting_specs' => [
            'locations' => [
                ['key' => '1234567', 'type' => 'neighborhood', 'name' => 'Vikhroli, Maharashtra, India', 'radius_km' => 5],
                ['key' => 'IN:400079', 'type' => 'zip', 'name' => '400079'],
            ],
            'custom_locations' => [['address' => 'Thane West, Maharashtra', 'name' => 'Thane West, Maharashtra', 'radius_km' => 3]],
        ]]))->assertCreated();

        $geo = $this->posted('/adsets')['targeting']['geo_locations'];
        $this->assertSame([['key' => 'IN:400079']], $geo['zips']);
        $this->assertArrayNotHasKey('neighborhoods', $geo);
        $this->assertContains(['address_string' => 'Vikhroli, Maharashtra, India', 'radius' => 5, 'distance_unit' => 'kilometer'], $geo['custom_locations']);
        $this->assertContains(['address_string' => 'Thane West, Maharashtra', 'radius' => 3, 'distance_unit' => 'kilometer'], $geo['custom_locations']);

        // A whole city still needs 17-80 km; an area 1-80; a custom location needs an address or a point.
        $city = fn (int $km) => $this->payload(['targeting_specs' => ['locations' => [['key' => '2295411', 'type' => 'city', 'name' => 'Mumbai', 'radius_km' => $km]]]]);
        $this->actingAs($user)->postJson('/api/social/ads/launch', $city(5))->assertStatus(422)->assertJsonValidationErrors('targeting_specs.locations.0.radius_km');
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['targeting_specs' => ['locations' => [['key' => '1', 'type' => 'zip', 'name' => '400079', 'radius_km' => 81]]]]))
            ->assertStatus(422)->assertJsonValidationErrors('targeting_specs.locations.0.radius_km');
        $this->actingAs($user)->postJson('/api/social/ads/launch', $this->payload(['targeting_specs' => ['custom_locations' => [['radius_km' => 3]]]]))
            ->assertStatus(422)->assertJsonValidationErrors('targeting_specs.custom_locations.0.latitude');
    }
}
