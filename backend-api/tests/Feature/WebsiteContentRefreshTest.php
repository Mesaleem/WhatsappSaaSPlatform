<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PublicSiteController;
use App\Models\SiteContent;
use App\Support\SiteContentDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** 2026-10-19: the website lists the new features; a saved copy of the old default makes way for them. */
class WebsiteContentRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_10_19_140000_refresh_website_feature_content.php');
    }

    public function test_the_new_features_are_on_the_website(): void
    {
        $content = PublicSiteController::content();
        $titles = array_column($content['features']['modules'], 'title');

        $this->assertContains('WhatsApp Flows', $titles);
        $this->assertStringContainsString('every one live', json_encode($content['features']));
        $this->assertStringContainsString('Click-to-WhatsApp ads', json_encode($content['features']));
        $this->assertStringContainsString('Needs an agent', json_encode($content['faq']));
    }

    public function test_a_saved_copy_of_the_old_default_is_removed_but_a_custom_one_is_kept(): void
    {
        $old = (new \ReflectionClassConstant($this->migration(), 'OLD_DEFAULTS'))->getValue();
        SiteContent::create(['key' => 'features', 'value' => $old['features']]);
        SiteContent::create(['key' => 'faq', 'value' => ['title' => 'Our own FAQ', 'items' => []]]);
        Cache::forget(PublicSiteController::CONTENT_CACHE_KEY);

        $this->migration()->up();

        $this->assertNull(SiteContent::where('key', 'features')->first(), 'the untouched old default makes way');
        $this->assertSame('Our own FAQ', SiteContent::where('key', 'faq')->value('value')['title'], 'a hand-edited section stays');
        $this->assertSame(SiteContentDefaults::get('features'), PublicSiteController::content()['features']);
    }
}
