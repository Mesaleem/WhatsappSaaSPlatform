<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Social\Publishing\MetaPublisher;
use App\Services\Social\Publishing\PublishRequest;
use App\Support\SubfolderUrlRoot;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 2026-12-05 — "image upload broken, Meta error 324" on production:
 *  - production serves the API from /WebHubs and public/index.php strips that prefix, so url() pointed at
 *    https://sahilmoney.in/api/media/social/... (404). SubfolderUrlRoot puts the prefix back on generated URLs;
 *  - Instagram publishes JPEG images only: PNG / WebP uploads are stored as JPEG, and a non-JPEG image URL
 *    sent to Instagram gets a clear message instead of a Meta error.
 */
class SocialMediaPublicUrlAndJpegTest extends TestCase
{
    use RefreshDatabase;

    private const UPLOAD = '/api/social/media/upload';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
    }

    private function tenantAdmin(): User
    {
        $account = Account::factory()->create();
        Subscription::factory()->create(['account_id' => $account->id]);
        // The upload is gated on the Ads or Social plan (red-team 2026-12-05).
        \App\Models\AccountEntitlement::firstOrCreate(['account_id' => $account->id, 'capability_id' => \App\Models\Capability::where('slug', 'ads')->value('id')], ['source' => 'manual_grant']);
        $user = User::factory()->create(['account_id' => $account->id, 'is_active' => true]);
        $user->assignRole('admin');

        return $user->fresh();
    }

    // ---------------------------------------------------------------- subfolder root

    public function test_the_stripped_subfolder_is_put_back_on_generated_urls(): void
    {
        // What production's index.php leaves behind: the prefix is gone from the URI Laravel sees.
        $request = Request::create('https://sahilmoney.in/api/social/media/upload', 'POST');
        $url = app('url');
        $url->setRequest($request);
        $this->assertSame('https://sahilmoney.in/api/media/social/social-media/1/a.jpg', $url->to('/api/media/social/social-media/1/a.jpg'), 'the bug: the prefix was lost');

        SubfolderUrlRoot::apply($url, $request, '/WebHubs');

        $this->assertSame('https://sahilmoney.in/WebHubs/api/media/social/social-media/1/a.jpg', $url->to('/api/media/social/social-media/1/a.jpg'));
        $this->assertSame('https://sahilmoney.in/WebHubs/api/webhooks/meta', url('/api/webhooks/meta'));
    }

    public function test_a_missing_or_odd_prefix_changes_nothing(): void
    {
        $request = Request::create('https://example.com/api/x');

        foreach ([null, '', 'WebHubs', '/', '/a b', '//evil.com', 123] as $prefix) {
            $url = new \Illuminate\Routing\UrlGenerator(app('router')->getRoutes(), $request);
            SubfolderUrlRoot::apply($url, $request, $prefix);
            $this->assertSame('https://example.com/p', $url->to('/p'), 'prefix '.var_export($prefix, true));
        }
    }

    // ---------------------------------------------------------------- JPEG uploads

    public function test_a_png_upload_is_stored_and_served_as_a_jpeg(): void
    {
        if (! function_exists('imagejpeg')) {
            $this->markTestSkipped('GD is not installed.');
        }
        Storage::fake('public');
        $user = $this->tenantAdmin();

        $response = $this->actingAs($user)->post(self::UPLOAD, ['media' => UploadedFile::fake()->image('poster.png', 60, 40)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'image')
            ->assertJsonPath('data.mime', 'image/jpeg');

        $path = $response->json('data.path');
        $this->assertMatchesRegularExpression('#^social-media/'.$user->account_id.'/[0-9a-f-]{36}\.jpg$#', $path);
        $this->assertSame(url('/api/media/social/'.$path), $response->json('data.url'));

        $bytes = Storage::disk('public')->get($path);
        $this->assertSame("\xFF\xD8\xFF", substr($bytes, 0, 3), 'a real JPEG');
        $this->assertSame(strlen($bytes), $response->json('data.size'));
        $this->assertSame([60, 40], array_slice(getimagesizefromstring($bytes), 0, 2), 'same size');
    }

    public function test_jpeg_gif_and_video_uploads_are_kept_as_they_are(): void
    {
        Storage::fake('public');
        $user = $this->tenantAdmin();
        $json = ['Accept' => 'application/json'];

        $jpg = $this->actingAs($user)->post(self::UPLOAD, ['media' => UploadedFile::fake()->image('a.jpg', 10, 10)], $json)->assertCreated();
        $this->assertStringEndsWith('.jpg', $jpg->json('data.path'));

        $gif = $this->actingAs($user)->post(self::UPLOAD, ['media' => UploadedFile::fake()->image('a.gif', 10, 10)], $json)->assertCreated();
        $this->assertStringEndsWith('.gif', $gif->json('data.path'));

        $mp4 = $this->actingAs($user)->post(self::UPLOAD, ['media' => UploadedFile::fake()->create('clip.mp4', 50, 'video/mp4')], $json)->assertCreated();
        $this->assertStringEndsWith('.mp4', $mp4->json('data.path'));
        $this->assertSame('video', $mp4->json('data.type'));
    }

    public function test_an_undecodable_png_is_kept_as_uploaded(): void
    {
        Storage::fake('public');
        $user = $this->tenantAdmin();

        $response = $this->actingAs($user)->post(self::UPLOAD, ['media' => UploadedFile::fake()->create('broken.png', 2, 'image/png')], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertStringEndsWith('.png', $response->json('data.path'));
    }

    // ---------------------------------------------------------------- Instagram JPEG rule

    public function test_instagram_refuses_a_non_jpeg_image_with_a_clear_message(): void
    {
        $meta = app(MetaPublisher::class);
        $png = 'https://sahilmoney.in/WebHubs/api/media/social/social-media/1/a.png';
        $jpg = 'https://sahilmoney.in/WebHubs/api/media/social/social-media/1/a.jpg';

        foreach (['post', 'story'] as $format) {
            $this->assertStringContainsString('JPEG images only', (string) $meta->validationError(new PublishRequest('instagram', 'x', $png, 'image', $format)), $format);
            $this->assertNull($meta->validationError(new PublishRequest('instagram', 'x', $jpg, 'image', $format)), $format);
        }

        $carousel = [['url' => $jpg, 'type' => 'image'], ['url' => $png, 'type' => 'image']];
        $this->assertStringContainsString('JPEG images only', (string) $meta->validationError(new PublishRequest('instagram', 'x', null, null, 'carousel', $carousel)));
        $this->assertNull($meta->validationError(new PublishRequest('instagram', 'x', null, null, 'carousel', [['url' => $jpg, 'type' => 'image'], ['url' => 'https://cdn.example.com/v.mp4', 'type' => 'video']])));

        // Facebook takes PNG; a URL without an extension is left to Meta.
        $this->assertNull($meta->validationError(new PublishRequest('facebook', 'x', $png, 'image', 'post')));
        $this->assertNull($meta->validationError(new PublishRequest('instagram', 'x', 'https://cdn.example.com/image?id=5', 'image', 'post')));
    }
}
