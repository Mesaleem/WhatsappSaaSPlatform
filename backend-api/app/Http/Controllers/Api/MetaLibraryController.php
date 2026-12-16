<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\SocialAccount;
use App\Support\MetaGraph;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class MetaLibraryController extends Controller
{
    use ResolvesTenantAccount;

    private function asset(Request $request): SocialAccount
    {
        $account = $this->requireTargetAccount($request);
        $request->validate(['ad_account_id' => 'required|integer|min:1']);
        $asset = SocialAccount::forAccount($account->id)->ofAssetType('meta_ad_account')
            ->where('provider', 'meta')->findOrFail($request->input('ad_account_id'));
        abort_unless($asset->connectionStatus() === 'connected' && $asset->access_token, 422, 'Reconnect this Meta ad account.');
        return $asset;
    }

    private function read(SocialAccount $asset, string $path, string $fields, array $params = []): array
    {
        try {
            $response = Http::withToken($asset->access_token)->timeout(10)->get(MetaGraph::BASE_URL.'/'.$path, ['fields' => $fields] + $params);
        } catch (ConnectionException) {
            abort(503, 'Meta did not respond. Try again later.');
        }
        abort_unless($response->successful() && is_array($response->json()) && !$response->json('error'), 422,
            'Meta could not return this data. Check business permissions and account eligibility.');
        return $response->json();
    }

    private function external(SocialAccount $asset)
    {
        return DB::table('external_meta_ads')->where('account_id', $asset->account_id)->where('social_account_id', $asset->id);
    }

    private function local(SocialAccount $asset)
    {
        return AdCampaign::forAccount($asset->account_id)->where('social_account_id', $asset->id)
            ->whereNotNull('meta_ad_id')->where('meta_ad_id', '<>', '');
    }

    public function index(Request $request)
    {
        $asset = $this->asset($request);
        $request->validate(['search' => 'nullable|string|max:100']);
        $like = '%'.$request->input('search').'%';
        $ads = $this->external($asset)->select('meta_ad_id', 'campaign_name', 'ad_name', 'delivery', 'updated_at')
            ->where(fn ($q) => $q->where('campaign_name', 'like', $like)->orWhere('ad_name', 'like', $like)->orWhere('meta_ad_id', 'like', $like))
            ->orderBy('campaign_name')->orderBy('id')->paginate(50);
        $local = $this->local($asset)->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('meta_ad_id', 'like', $like))
            ->latest('id')->limit(50)->get(['meta_ad_id', 'name']);
        $tests = DB::table('meta_creative_tests')->where('account_id', $asset->account_id)->where('social_account_id', $asset->id)
            ->latest('id')->limit(20)->get(['id', 'study_id', 'status', 'settings'])->each(function ($test) {
                $test->settings = json_decode($test->settings, true);
            });
        return response()->json(compact('ads', 'local', 'tests'));
    }

    /** A bounded snapshot, never an enrolment in the spend guard. Only follow opaque cursors. */
    public function import(Request $request)
    {
        $asset = $this->asset($request);
        $data = $request->validate(['after' => 'nullable|string|max:4096']);
        $response = $this->read($asset, rawurlencode($asset->provider_id).'/ads', 'id,name,campaign{id,name},effective_status',
            ['limit' => 100, 'after' => $data['after'] ?? null]);
        abort_unless(is_array($response['data'] ?? null), 502, 'Invalid ad list from Meta.');
        $known = $this->local($asset)->pluck('meta_ad_id')->flip();
        $rows = [];
        foreach ($response['data'] as $ad) {
            $id = (string) ($ad['id'] ?? '');
            $campaign = $ad['campaign'] ?? [];
            if (!ctype_digit($id) || isset($known[$id]) || !ctype_digit((string) ($campaign['id'] ?? ''))) {
                continue;
            }
            $rows[] = [
                'account_id' => $asset->account_id, 'social_account_id' => $asset->id, 'meta_ad_id' => $id,
                'meta_campaign_id' => $campaign['id'], 'campaign_name' => mb_substr($campaign['name'] ?? $campaign['id'], 0, 255),
                'ad_name' => mb_substr($ad['name'] ?? $id, 0, 255), 'delivery' => mb_substr($ad['effective_status'] ?? 'Unknown', 0, 64),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        if ($rows) {
            DB::table('external_meta_ads')->upsert($rows, ['account_id', 'meta_ad_id'],
                ['campaign_name', 'ad_name', 'delivery', 'updated_at', 'social_account_id', 'meta_campaign_id']);
        }
        return response()->json(['synced' => count($rows), 'after' => isset($response['paging']['next']) ? ($response['paging']['cursors']['after'] ?? null) : null]);
    }

    public function study(Request $request)
    {
        $asset = $this->asset($request);
        $data = $request->validate([
            'confirm' => 'required|accepted', 'name' => 'required|string|max:100',
            'ads' => 'required|array|list|size:2', 'ads.*' => 'required|string|regex:/^[0-9]{1,64}$/D|distinct',
            'percent' => 'required|integer|between:1,100',
            'start' => 'required|integer|gt:'.time(), 'end' => 'required|integer|gt:start|max:4102444800',
        ]);
        $ids = $data['ads'];
        $available = $this->local($asset)->whereIn('meta_ad_id', $ids)->pluck('meta_ad_id')
            ->merge($this->external($asset)->whereIn('meta_ad_id', $ids)->pluck('meta_ad_id'))->all();
        abort_if(array_diff($ids, $available), 422, 'Choose two ads from this account.');
        $business = $this->read($asset, rawurlencode($asset->provider_id), 'business{id}')['business']['id'] ?? '';
        abort_unless(ctype_digit((string) $business), 422, 'This test needs a Meta business linked to the ad account.');
        $payload = [
            'name' => $data['name'], 'type' => 'SPLIT_TEST_V2',
            'creative_test_config' => ['lifetime_budget_percentage' => (int) $data['percent']],
            'cells' => [
                ['name' => 'A', 'treatment_percentage' => 50, 'ads' => [$ids[0]]],
                ['name' => 'B', 'treatment_percentage' => 50, 'ads' => [$ids[1]]],
            ],
            'start_time' => (int) $data['start'], 'cooldown_start_time' => (int) $data['start'],
            'end_time' => (int) $data['end'], 'observation_end_time' => (int) $data['end'],
        ];
        sort($ids, SORT_STRING);
        $fingerprint = hash('sha256', json_encode([$asset->provider_id, $ids, $payload['start_time'], $payload['end_time']]));
        $tests = DB::table('meta_creative_tests');
        $created = $tests->insertOrIgnore([
            'fingerprint' => $fingerprint, 'account_id' => $asset->account_id, 'social_account_id' => $asset->id,
            'requested_by' => $request->user()->id, 'settings' => json_encode($data, JSON_THROW_ON_ERROR),
            'status' => 'unconfirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        abort_unless($created, 409, 'This test has already been submitted. Check its status before trying again.');
        $entry = $tests->where('fingerprint', $fingerprint);
        $unknown = 'Submission unconfirmed. Check Meta Experiments before submitting another test.';
        try {
            $response = Http::withToken($asset->access_token)->timeout(15)->post(MetaGraph::BASE_URL.'/'.$business.'/ad_studies', $payload);
        } catch (ConnectionException) {
            abort(503, $unknown);
        }
        if ($response->clientError() && $response->json('error.code')) {
            $entry->delete();
            abort(422, 'Meta declined the test. Check eligibility, ad set, budget and dates.');
        }
        $study = $response->json('id');
        abort_unless($response->successful() && ctype_digit((string) $study), 502, $unknown);
        $entry->update(['status' => 'submitted', 'study_id' => $study, 'updated_at' => now()]);
        return response()->json(['study_id' => $study], 201);
    }

    public function results(Request $request, int $id)
    {
        $asset = $this->asset($request);
        $test = DB::table('meta_creative_tests')->where('account_id', $asset->account_id)->where('social_account_id', $asset->id)
            ->whereNotNull('study_id')->find($id);
        abort_unless($test, 404);
        $objective = $this->read($asset, $test->study_id.'/objectives', 'id')['data'][0]['id'] ?? '';
        $results = ctype_digit((string) $objective) ? ($this->read($asset, $objective, 'results')['results'] ?? []) : [];
        $ids = json_decode($test->settings, true)['ads'];
        $best = collect($results['high_performer_ids'] ?? [])->map(fn ($value) => (string) $value)->intersect($ids)->values();
        return response()->json(['high_performers' => $best]);
    }
}
