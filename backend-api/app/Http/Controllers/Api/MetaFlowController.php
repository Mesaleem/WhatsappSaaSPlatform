<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\MetaFlow;
use App\Services\Ai\AiAuthorizer;
use App\Services\Ai\MetaFlowWriterService;
use App\Services\WhatsApp\MetaFlowJson;
use App\Services\WhatsApp\MetaFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Meta WhatsApp Flows -- in-chat forms (owner request 2026-10-18, like Connexxa). Meta plans only:
 * the route carries the Journey Builder's gates (chatbot module, journey_automation, manage-chatbot)
 * and every action here also requires the client's plan to run on the official Meta API.
 *
 *   GET    /api/whatsapp/meta-flows                 list (+ the blank starter JSON)
 *   POST   /api/whatsapp/meta-flows                 save a draft {name, categories[], flow_json, endpoint_uri?}
 *   GET    /api/whatsapp/meta-flows/{id}
 *   PUT    /api/whatsapp/meta-flows/{id}            edit a draft (published flows are read-only on Meta)
 *   DELETE /api/whatsapp/meta-flows/{id}            delete (a published flow is deprecated on Meta)
 *   POST   /api/whatsapp/meta-flows/{id}/sync       send to Meta -> Meta's validation errors
 *   POST   /api/whatsapp/meta-flows/{id}/publish
 *   GET    /api/whatsapp/meta-flows/{id}/preview    Meta's preview link
 *   POST   /api/whatsapp/meta-flows/{id}/clone      a new editable draft
 *   POST   /api/whatsapp/meta-flows/ai-generate     {description, category?, current_json?} -> a draft (AI credits)
 */
class MetaFlowController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(private readonly MetaFlowService $meta)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $account = $this->metaAccount($request);

        return response()->json([
            'data' => MetaFlow::query()->forAccount($account->id)->orderByDesc('updated_at')->get()->map(fn (MetaFlow $f) => $this->present($f, false))->values(),
            'categories' => MetaFlow::CATEGORIES,
            'blank' => MetaFlowJson::blank(),
            'meta_connected' => $this->metaConnected($account),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->find($request, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->metaAccount($request);
        $data = $this->validated($request, $account);
        $check = MetaFlowJson::check($data['flow_json']);

        $flow = MetaFlow::query()->create([
            'account_id' => $account->id,
            'name' => $data['name'],
            'categories' => $data['categories'],
            'flow_json' => json_encode(MetaFlowJson::normalize($data['flow_json']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            'first_screen' => $check['first_screen'],
            'endpoint_uri' => $data['endpoint_uri'] ?? null,
            'status' => MetaFlow::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Flow saved as a draft.', 'data' => $this->present($flow)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        $this->assertEditable($flow);
        $data = $this->validated($request, $flow->account, $flow->id);
        $check = MetaFlowJson::check($data['flow_json']);

        $flow->fill([
            'name' => $data['name'],
            'categories' => $data['categories'],
            'flow_json' => json_encode(MetaFlowJson::normalize($data['flow_json']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            'first_screen' => $check['first_screen'],
            'endpoint_uri' => $data['endpoint_uri'] ?? null,
        ]);
        // A changed draft has not been checked by Meta yet.
        if ($flow->isDirty('flow_json')) {
            $flow->meta_validation_errors = null;
        }
        $flow->save();

        return response()->json(['message' => 'Flow saved.', 'data' => $this->present($flow)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        try {
            $this->meta->remove($flow);
        } catch (RuntimeException $e) {
            return $this->refused($e);
        }
        $flow->delete();

        return response()->json(['message' => $flow->status === MetaFlow::STATUS_PUBLISHED ? 'Flow deprecated on Meta and removed here.' : 'Flow deleted.']);
    }

    public function sync(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        $this->assertEditable($flow);
        $check = MetaFlowJson::check(json_decode($flow->flow_json, true));
        if ($check['errors'] !== []) {
            return response()->json(['message' => 'Fix these first: '.implode(' ', $check['errors']), 'errors' => ['flow_json' => $check['errors']]], 422);
        }

        try {
            $flow = $this->meta->sync($flow);
        } catch (RuntimeException $e) {
            return $this->refused($e);
        }

        $errors = $flow->meta_validation_errors ?? [];

        return response()->json([
            'message' => $errors === [] ? 'Sent to Meta. Meta found no problems — you can publish it.' : 'Sent to Meta. Meta found '.count($errors).' problem(s) to fix.',
            'data' => $this->present($flow),
        ]);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        $this->assertEditable($flow);
        try {
            $flow = $this->meta->publish($flow);
        } catch (RuntimeException $e) {
            return $this->refused($e);
        }

        return response()->json(['message' => 'Flow published. Use it in a journey\'s WhatsApp Flow node.', 'data' => $this->present($flow)]);
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        try {
            return response()->json(['data' => $this->meta->preview($flow)]);
        } catch (RuntimeException $e) {
            return $this->refused($e);
        }
    }

    public function clone(Request $request, int $id): JsonResponse
    {
        $flow = $this->find($request, $id);
        $name = mb_substr($flow->name.' copy', 0, 50);
        for ($n = 2; MetaFlow::query()->forAccount($flow->account_id)->where('name', $name)->exists(); $n++) {
            $name = mb_substr($flow->name, 0, 44).' copy '.$n;
        }

        $copy = MetaFlow::query()->create([
            'account_id' => $flow->account_id, 'name' => $name, 'categories' => $flow->categories, 'flow_json' => $flow->flow_json,
            'first_screen' => $flow->first_screen, 'endpoint_uri' => $flow->endpoint_uri, 'status' => MetaFlow::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Copied as a new draft.', 'data' => $this->present($copy)], 201);
    }

    public function generate(Request $request, AiAuthorizer $authorizer, MetaFlowWriterService $writer): JsonResponse
    {
        $account = $this->metaAccount($request);
        $data = $request->validate([
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'category' => ['nullable', Rule::in(MetaFlow::CATEGORIES)],
            'current_json' => ['nullable', 'array'],
        ], ['description.min' => 'Describe the flow in a little more detail: what it is for and which fields to collect.']);

        // The basic AI writing helpers every client has: AI credits are charged, the plan's `ai`
        // capability is not required (like the template and message writers).
        $authorization = $authorizer->forUser($request->user(), $account->id, 'chatbot', 'manage-chatbot', 'meta_flows', requireCapability: false);
        $key = 'ai_write:flow:u'.$request->user()->id.':auto:'.sha1((string) json_encode([$account->id, $data])).':'.intdiv(now()->getTimestamp(), 10);

        return response()->json(['data' => $writer->generate($authorization, $key, $data['description'], $data['category'] ?? null, $data['current_json'] ?? null)]);
    }

    // ---------------------------------------------------------------- internals

    /** The client account, refused unless its plan runs on the official Meta API. */
    private function metaAccount(Request $request): Account
    {
        $account = $this->requireAccount($request, 'Select a client from the header to manage its WhatsApp Flows.');
        if ($account->currentSubscription?->engine_type !== 'meta') {
            // 2026-10-19: the Super Admin is not asked to upgrade — it picks a client that is on a Meta plan.
            $superAdmin = (bool) $request->attributes->get('is_super_admin') || $request->user()?->hasRole('super_admin');
            abort(response()->json([
                'message' => $superAdmin
                    ? 'WhatsApp Flows belong to clients on a Meta plan (Meta Growth / Meta Pro). Pick such a client from the header to manage its flows.'
                    : 'WhatsApp Flows are part of the Meta plans (official WhatsApp Business API). Upgrade to Meta Growth or Meta Pro to use them.',
                'error_code' => 'META_PLAN_REQUIRED',
            ], 403));
        }

        return $account;
    }

    private function find(Request $request, int $id): MetaFlow
    {
        $account = $this->metaAccount($request);
        $flow = MetaFlow::query()->forAccount($account->id)->find($id);
        abort_if($flow === null, 404, 'Flow not found.');
        $flow->setRelation('account', $account);

        return $flow;
    }

    private function assertEditable(MetaFlow $flow): void
    {
        if (! $flow->isEditable()) {
            abort(response()->json(['message' => 'A published flow cannot be changed on Meta. Copy it to make an editable draft.', 'error_code' => 'FLOW_NOT_EDITABLE'], 422));
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Account $account, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('meta_flows', 'name')->where('account_id', $account->id)->ignore($ignoreId)],
            'categories' => ['required', 'array', 'min:1', 'max:3'],
            'categories.*' => ['string', Rule::in(MetaFlow::CATEGORIES)],
            'flow_json' => ['required'],
            'endpoint_uri' => ['nullable', 'url:https', 'max:500'],
        ], ['name.unique' => 'You already have a flow with this name.']);

        $json = is_string($data['flow_json']) ? json_decode($data['flow_json'], true) : $data['flow_json'];
        if (! is_array($json)) {
            abort(response()->json(['message' => 'The Flow JSON is not valid JSON.', 'errors' => ['flow_json' => ['The Flow JSON is not valid JSON.']]], 422));
        }
        $data['flow_json'] = $json;
        $data['categories'] = array_values(array_unique($data['categories']));

        return $data;
    }

    private function metaConnected(Account $account): bool
    {
        $session = \App\Models\WhatsAppSession::query()->where('account_id', $account->id)->first();

        return (bool) ($session?->meta_waba_id && $session?->meta_access_token);
    }

    private function refused(RuntimeException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'error_code' => 'META_FLOW_FAILED'], 422);
    }

    /** @return array<string, mixed> */
    private function present(MetaFlow $flow, bool $withJson = true): array
    {
        $json = json_decode($flow->flow_json, true);

        return [
            'id' => $flow->id,
            'name' => $flow->name,
            'categories' => $flow->categories,
            'status' => $flow->status,
            'meta_flow_id' => $flow->meta_flow_id,
            'first_screen' => $flow->first_screen,
            'endpoint_uri' => $flow->endpoint_uri,
            'screens' => MetaFlowJson::check($json)['screens'],
            'local_errors' => MetaFlowJson::check($json)['errors'],
            'meta_validation_errors' => $flow->meta_validation_errors,
            'synced_at' => $flow->synced_at?->toIso8601String(),
            'published_at' => $flow->published_at?->toIso8601String(),
            'updated_at' => $flow->updated_at?->toIso8601String(),
            // Decoded as objects, so empty objects stay {} in the response (Meta refuses []).
            ...($withJson ? ['flow_json' => json_decode($flow->flow_json)] : []),
        ];
    }
}
