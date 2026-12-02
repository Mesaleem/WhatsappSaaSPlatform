<?php

namespace App\Http\Controllers\Api\Industry;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Education\EducationSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Education → Settings (2026-12-02): what kind of institute this is (the app's words follow it:
 * Batch / Class / Course) and how parents pay (UPI on the fee page, a note on receipts).
 *
 *   GET|PUT /industry/education/settings
 */
class EducationSettingsController extends Controller
{
    use ResolvesTenantAccount;

    public function show(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);

        return response()->json(['data' => $this->present(EducationSetting::for((int) $account->id))]);
    }

    /** @return array<string, mixed> the settings + the public enquiry form link (2026-12-02) */
    private function present(EducationSetting $settings): array
    {
        return $settings->present() + ['enquiry_url' => app(\App\Services\Mail\SystemMailer::class)->url('/enquiry/'.$settings->enquiryToken())];
    }

    public function update(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'institution_type' => ['required', Rule::in(EducationSetting::TYPES)],
            // A UPI ID looks like name@bank.
            'upi_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9.\-_]{2,256}@[A-Za-z]{2,64}$/'],
            'upi_name' => ['nullable', 'string', 'max:100'],
            'receipt_note' => ['nullable', 'string', 'max:300'],
            'enquiry_auto_reply' => ['sometimes', 'boolean'],
        ], ['upi_id.regex' => 'Enter a UPI ID like yourname@okbank.']);

        $settings = EducationSetting::for((int) $account->id);
        $settings->fill([
            'institution_type' => $data['institution_type'],
            'upi_id' => ($data['upi_id'] ?? null) ?: null,
            'upi_name' => trim((string) ($data['upi_name'] ?? '')) ?: null,
            'receipt_note' => trim((string) ($data['receipt_note'] ?? '')) ?: null,
        ] + (array_key_exists('enquiry_auto_reply', $data) ? ['enquiry_auto_reply' => (bool) $data['enquiry_auto_reply']] : []))->save();

        return response()->json(['message' => 'Education settings saved.', 'data' => $this->present($settings)]);
    }
}
