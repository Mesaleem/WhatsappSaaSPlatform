<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Industry\EducationEnquiryController;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CrmLead;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationSetting;
use App\Services\Education\EducationEnquiryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An institute's public admission enquiry form (2026-12-02), shared as a link (/enquiry/{token}) on
 * WhatsApp, Instagram, a poster QR code… No login; the random token names one institute.
 *
 *   GET  /api/public/enquiry/{token}   the institute's name, type and active classes / batches
 *   POST /api/public/enquiry/{token}   send an enquiry (becomes a lead, source website)
 */
class EducationPublicEnquiryController extends Controller
{
    public function show(string $token): JsonResponse
    {
        [$account, $settings] = $this->resolve($token);

        return response()->json(['data' => [
            'institute' => (string) $account->company_name,
            'institution_type' => $settings->institution_type ?? 'tuition',
            'groups' => EducationGroup::query()->forAccount($account->id)->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ]]);
    }

    public function store(Request $request, string $token, EducationEnquiryService $enquiries): JsonResponse
    {
        [$account] = $this->resolve($token);
        $data = $request->validate(EducationEnquiryController::rules() + [
            // Honeypot: a hidden field real visitors never fill.
            'website' => ['prohibited'],
        ], ['phone_number.regex' => 'Enter a valid mobile number.']);
        unset($data['website']);

        $enquiries->create($account, $data, CrmLead::SOURCE_WEBSITE, fromPublicForm: true);

        return response()->json(['message' => 'Thank you! The institute will contact you soon.'], 201);
    }

    /** @return array{0: Account, 1: EducationSetting} */
    private function resolve(string $token): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1, 404, 'This enquiry form is not available.');
        $settings = EducationSetting::query()->where('enquiry_token', $token)->first();
        $account = $settings ? Account::query()->find($settings->account_id) : null;
        abort_unless($account !== null && $account->status === 'active', 404, 'This enquiry form is not available.');

        return [$account, $settings];
    }
}
