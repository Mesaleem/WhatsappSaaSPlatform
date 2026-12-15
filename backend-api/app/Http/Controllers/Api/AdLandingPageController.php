<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\AdLandingPage;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdLandingPageController extends Controller
{
    use ResolvesTenantAccount;

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $input = $request->validate([
            'facebook_page_id' => ['required', 'integer', 'min:1'],
            'headline' => ['required', 'string', 'max:255'],
            'kind' => ['sometimes', 'in:privacy'],
            'primary_text' => ['required', 'string', $request->input('kind') === 'privacy' ? 'max:12000' : 'max:2000'],
            'media_url' => ['nullable', 'string', 'max:2048'],
            'cover_url' => ['nullable', 'string', 'max:2048'],
            'whatsapp' => ['nullable', 'string', 'regex:/^[1-9][0-9]{7,14}$/D'],
        ]);
        $page = SocialAccount::query()->forAccount($account->id)->ofAssetType('facebook_page')
            ->where('provider', 'meta')->findOrFail($input['facebook_page_id']);

        // Publish only explicitly public fields. Never expose the draft, audience, tokens or billing data.
        $media = $this->media($input['media_url'] ?? null, $account->id);
        $video = $media && preg_match('/\.(mp4|mov|webm|m4v)$/i', $media);
        $content = [
            'brand' => $page->name ?: 'Facebook Page',
            'facebook' => 'https://www.facebook.com/'.rawurlencode($page->provider_id),
            'headline' => $input['headline'],
            'body' => $input['primary_text'],
            'whatsapp' => $input['whatsapp'] ?? null,
            'image' => $video ? $this->media($input['cover_url'] ?? null, $account->id, true) : $media,
            'video' => $video ? $media : null,
        ];

        // Immutable snapshots: editing a draft must never change an already running ad's page.
        if (($input['kind'] ?? null) === 'privacy') {
            $content['kind'] = 'privacy';
            $content['headline'] = 'Privacy policy';
            $content['image'] = $content['video'] = $content['whatsapp'] = null;
        }
        $landing = AdLandingPage::firstOrCreate([
            'account_id' => $account->id,
            'fingerprint' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)),
        ], [
            'slug' => (substr(Str::slug($content['headline']), 0, 64) ?: 'offer').'-'.bin2hex(random_bytes(12)),
            'content' => $content,
        ]);

        return response()->json(['data' => $landing->publicLink()], $landing->wasRecentlyCreated ? 201 : 200);
    }

    private function media(?string $url, int $accountId, bool $cover = false): ?string
    {
        if (!$url) {
            return null;
        }
        $folder = "social-media/{$accountId}/";
        $prefix = url('/api/media/social/'.$folder).'/';
        $file = substr($url, strlen($prefix));
        $extensions = $cover ? 'jpg|jpeg|png|gif|webp' : 'jpg|jpeg|png|gif|webp|mp4|mov|webm|m4v';
        if (!str_starts_with($url, $prefix) || !preg_match("/^[a-zA-Z0-9_-]+\\.({$extensions})$/iD", $file)
            || !Storage::disk(config('social.media.disk', 'public'))->exists($folder.$file)) {
            throw ValidationException::withMessages([$cover ? 'cover_url' : 'media_url' => 'Please upload the creative again for this client.']);
        }

        return $url;
    }

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $pages = AdLandingPage::where('account_id', $account->id)->latest('id')->simplePaginate(10);

        return response()->json([
            'data' => $pages->getCollection()->map(fn ($page) => $page->publicLink()),
            'more' => $pages->hasMorePages(),
        ]);
    }

    public function destroy(Request $request, int $id): Response
    {
        $account = $this->requireTargetAccount($request);
        AdLandingPage::where('account_id', $account->id)->findOrFail($id)->delete();

        return response()->noContent();
    }

    public function show(string $slug): Response
    {
        $landing = AdLandingPage::where('slug', $slug)->whereIn('account_id', function ($query) {
            $query->select('id')->from('accounts')->where('status', 'active');
        })->firstOrFail();

        return response()->view('ads.landing', $landing->content, 200, [
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, noarchive',
        ]);
    }
}
