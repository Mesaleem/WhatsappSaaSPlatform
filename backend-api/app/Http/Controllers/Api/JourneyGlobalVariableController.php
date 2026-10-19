<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\JourneyGlobalVariable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Global journey variables (owner request 2026-10-18, like Connexxa's "Manage Variables" Global
 * type). Same gates as the Journey Builder.
 *
 *   GET /api/whatsapp/global-variables          the account's list
 *   PUT /api/whatsapp/global-variables          {variables: [{name, data_type, default_value?}]} replaces it
 */
class JourneyGlobalVariableController extends Controller
{
    use ResolvesTenantAccount;

    public function index(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client from the header to manage its variables.');

        return response()->json(['data' => $this->list($account->id)]);
    }

    public function replace(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client from the header to manage its variables.');
        $data = $request->validate([
            'variables' => ['present', 'array', 'max:200'],
            'variables.*.name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/'],
            'variables.*.data_type' => ['required', Rule::in(JourneyGlobalVariable::TYPES)],
            'variables.*.default_value' => ['nullable', 'string', 'max:5000'],
        ], ['variables.*.name.regex' => 'Variable names use letters, numbers and underscores, starting with a letter or underscore.']);

        $names = array_map(fn ($v) => $v['name'], $data['variables']);
        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['variables' => ['Two global variables have the same name.']]);
        }

        DB::transaction(function () use ($account, $data) {
            JourneyGlobalVariable::query()->where('account_id', $account->id)->delete();
            foreach ($data['variables'] as $v) {
                JourneyGlobalVariable::query()->create([
                    'account_id' => $account->id,
                    'name' => $v['name'],
                    'data_type' => $v['data_type'],
                    'default_value' => $v['default_value'] ?? null,
                ]);
            }
        });

        return response()->json(['message' => 'Global variables saved.', 'data' => $this->list($account->id)]);
    }

    /** @return list<array<string, mixed>> */
    private function list(int $accountId): array
    {
        return JourneyGlobalVariable::query()->where('account_id', $accountId)->orderBy('name')->get()
            ->map(fn (JourneyGlobalVariable $v) => ['id' => $v->id, 'name' => $v->name, 'data_type' => $v->data_type, 'default_value' => $v->default_value])
            ->values()->all();
    }
}
