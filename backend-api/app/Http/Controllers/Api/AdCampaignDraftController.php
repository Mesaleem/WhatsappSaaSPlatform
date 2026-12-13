<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\AdCampaignDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 2026-12-13 (owner request): drafts of the paid-ad launch form.
 *
 * GET    /api/social/ads/drafts        — this account's drafts, newest first (no form: a list stays small)
 * GET    /api/social/ads/drafts/{id}   — one draft with its form, to continue it
 * POST   /api/social/ads/drafts        — save the form as a new draft
 * PUT    /api/social/ads/drafts/{id}   — save over an existing draft
 * DELETE /api/social/ads/drafts/{id}   — discard a draft
 *
 * A draft is only stored form state; nothing is checked against Meta here. It
 * is launched through POST /social/ads/launch with `draft_id`, which runs every
 * normal launch check and deletes the draft when the launch succeeds.
 * Tenant: always the resolved target account (never a body/query account_id).
 */
class AdCampaignDraftController extends Controller
{
    use ResolvesTenantAccount;

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        $drafts = AdCampaignDraft::query()->forAccount($account->id)
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(AdCampaignDraft::MAX_PER_ACCOUNT)
            ->get(['id', 'name', 'last_error', 'last_error_at', 'created_at', 'updated_at'])
            ->map(fn (AdCampaignDraft $d) => $this->present($d, withForm: false));

        return response()->json(['data' => $drafts]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json(['data' => $this->present(AdCampaignDraft::query()->forAccount($account->id)->findOrFail($id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $this->validated($request);

        if (AdCampaignDraft::query()->forAccount($account->id)->count() >= AdCampaignDraft::MAX_PER_ACCOUNT) {
            throw ValidationException::withMessages(['name' => 'You already have '.AdCampaignDraft::MAX_PER_ACCOUNT.' drafts. Delete some before saving another.']);
        }

        $draft = AdCampaignDraft::create([
            'account_id' => $account->id,
            'created_by_user_id' => $request->user()?->id,
            'name' => $data['name'],
            'form' => $data['form'],
        ]);

        return response()->json(['message' => 'Draft saved.', 'data' => $this->present($draft)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $draft = AdCampaignDraft::query()->forAccount($account->id)->findOrFail($id);
        $data = $this->validated($request);

        $draft->update(['name' => $data['name'], 'form' => $data['form']]);

        return response()->json(['message' => 'Draft saved.', 'data' => $this->present($draft->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        AdCampaignDraft::query()->forAccount($account->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Draft deleted.']);
    }

    /** @return array{name: string, form: array<string, mixed>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'form' => ['required', 'array'],
        ]);

        $json = json_encode($data['form']);
        if ($json === false || strlen($json) > AdCampaignDraft::MAX_FORM_BYTES) {
            throw ValidationException::withMessages(['form' => 'This draft is too large to save.']);
        }

        $name = trim((string) ($data['name'] ?? ''));

        return ['name' => $name !== '' ? $name : 'Untitled draft', 'form' => $data['form']];
    }

    private function present(AdCampaignDraft $draft, bool $withForm = true): array
    {
        return [
            'id' => $draft->id,
            'name' => $draft->name,
            ...($withForm ? ['form' => $draft->form] : []),
            'last_error' => $draft->last_error,
            'last_error_at' => $draft->last_error_at?->toIso8601String(),
            'created_at' => $draft->created_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
        ];
    }
}
