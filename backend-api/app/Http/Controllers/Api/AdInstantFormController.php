<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\AdLandingPage;
use App\Support\MetaGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AdInstantFormController extends Controller
{
    use ResolvesTenantAccount;

    /** Publish only on explicit confirmation. No campaign, spend or test lead is created here. */
    public function __invoke(Request $request): JsonResponse
    {
        $account = $this->requireTargetAccount($request);
        $data = $request->validate([
            'facebook_page_id' => ['required', 'integer', 'min:1'],
            'publish' => ['required', 'accepted'],
            'name' => ['required', 'string', 'max:100'],
            'locale' => ['required', 'in:EN_GB,EN_US,HI_IN'],
            'mode' => ['required', 'in:volume,quality'],
            'privacy_url' => ['required', 'string', 'url:https', 'max:2048'],
            'intro' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'required_with:intro', 'max:300'],
            'email' => ['required', 'in:none,personal,work'],
            'city' => ['boolean'],
            'extra_fields' => ['sometimes', 'array', 'list', 'max:9'],
            'extra_fields.*' => ['required', 'distinct', 'in:COMPANY_NAME,JOB_TITLE,WEBSITE,WORK_PHONE_NUMBER,WHATSAPP_NUMBER,POST_CODE,STATE,COUNTRY,STREET_ADDRESS'],
            'consent' => ['sometimes', 'array:notice,checkbox,required'],
            'consent.notice' => ['required_with:consent', 'string', 'max:500'],
            'consent.checkbox' => ['required_with:consent', 'string', 'max:150'],
            'consent.required' => ['required_with:consent', 'boolean'],
            'otp' => ['required', 'in:NOT_ENABLED,OTP_REQUIRED,OTP_OPTIONAL'],
            'questions' => ['sometimes', 'array', 'list', 'max:5'],
            'questions.*' => ['array:label,options,conditional_questions_group_id'],
            'questions.*.conditional_questions_group_id' => ['sometimes', 'string', 'regex:/^[1-9][0-9]{0,31}$/D'],
            'questions.*.label' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'questions.*.options' => ['sometimes', 'array', 'list', 'min:2', 'max:10'],
            'questions.*.options.*' => ['required', 'string', 'max:80'],
            'thanks' => ['nullable', 'string', 'max:60'],
            'completion' => ['sometimes', 'in:VIEW_WEBSITE,CALL_BUSINESS,BOOK_ON_WEBSITE,NONE'],
            'business_phone' => ['nullable', 'required_if:completion,CALL_BUSINESS', 'string', 'regex:/^\+[1-9]\d{6,14}$/D'],
            'follow_up' => ['nullable', 'required_if:completion,VIEW_WEBSITE,BOOK_ON_WEBSITE', 'string', 'url:https', 'max:2048'],
        ]);
        $page = SocialAccount::query()->forAccount($account->id)->ofAssetType('facebook_page')
            ->where('provider', 'meta')->findOrFail($data['facebook_page_id']);
        $prefix = url('/api/landing').'/';
        if (str_starts_with($data['privacy_url'], $prefix)) {
            $policy = AdLandingPage::where('account_id', $account->id)->where('slug', substr($data['privacy_url'], strlen($prefix)))->first();
            if (($policy?->content['kind'] ?? '') !== 'privacy' || $policy->content['facebook'] !== 'https://www.facebook.com/'.rawurlencode($page->provider_id)) {
                throw ValidationException::withMessages(['privacy_url' => 'Use the public privacy policy published for this Facebook Page.']);
            }
        }
        if ($page->connectionStatus() !== 'connected' || !$page->access_token) {
            throw ValidationException::withMessages(['facebook_page_id' => 'Reconnect this Facebook Page in Social Accounts.']);
        }
        $questions = [['type' => 'FULL_NAME', 'key' => 'full_name'], ['type' => 'PHONE', 'key' => 'phone_number']];
        if ($data['email'] !== 'none') {
            $questions[] = ['type' => 'EMAIL', 'key' => 'email'];
        }
        if ($data['city'] ?? false) {
            $questions[] = ['type' => 'CITY', 'key' => 'city'];
        }
        foreach ($data['extra_fields'] ?? [] as $field) {
            $questions[] = ['type' => $field, 'key' => strtolower($field)];
        }
        foreach ($data['questions'] ?? [] as $i => $question) {
            $item = ['type' => 'CUSTOM', 'key' => "custom_$i", 'label' => $question['label']];
            if (isset($question['conditional_questions_group_id'])) {
                if (isset($question['options'])) {
                    throw ValidationException::withMessages(["questions.$i.options" => 'Use a Meta conditional group or manual choices.']);
                }
                $item['conditional_questions_group_id'] = $question['conditional_questions_group_id'];
            }
            if (isset($question['options'])) {
                $options = $question['options'];
                if (count(array_unique(array_map('mb_strtolower', $options))) !== count($options)) {
                    throw ValidationException::withMessages(["questions.$i.options" => 'Use distinct choices for each question.']);
                }
                foreach ($options as $index => $text) {
                    $item['options'][] = ['key' => "choice_{$i}_{$index}", 'value' => $text];
                }
            }
            $questions[] = $item;
        }
        $body = [
            'name' => $data['name'], 'questions' => $questions, 'locale' => $data['locale'],
            'privacy_policy' => ['url' => $data['privacy_url'], 'link_text' => 'Privacy policy'],
            'is_optimized_for_quality' => $data['mode'] === 'quality',
        ];
        if ($data['email'] === 'work') {
            $body['should_enforce_work_email'] = true;
        }
        if ($data['otp'] !== 'NOT_ENABLED') {
            $body['phone_otp_verification_type'] = $data['otp'];
        }
        if (!empty($data['intro'])) {
            $body['context_card'] = ['title' => $data['intro'], 'style' => 'PARAGRAPH_STYLE', 'content' => [$data['description']]];
        }
        if (isset($data['consent'])) {
            $consent = $data['consent'];
            if (empty($consent)) {
                throw ValidationException::withMessages(['consent' => 'Complete the consent section.']);
            }
            $body['custom_disclaimer'] = [
                'title' => $data['locale'] === 'HI_IN' ? 'सहमति' : 'Consent',
                'body' => ['text' => $consent['notice']],
                'checkboxes' => [['key' => 'follow_up', 'text' => $consent['checkbox'],
                    'is_required' => (bool) $consent['required'], 'is_checked_by_default' => false]],
            ];
        }
        $action = $data['completion'] ?? (empty($data['follow_up']) ? 'NONE' : 'VIEW_WEBSITE');
        if (!empty($data['thanks']) || $action !== 'NONE') {
            $body['thank_you_page'] = ['title' => $data['thanks'] ?? 'Thank you', 'button_type' => $action];
            if ($action === 'CALL_BUSINESS') {
                $body['thank_you_page'] += ['business_phone_number' => $data['business_phone'], 'button_text' => 'Call now'];
            } elseif ($action !== 'NONE') {
                $body['thank_you_page'] += ['website_url' => $data['follow_up'],
                    'button_text' => $action === 'BOOK_ON_WEBSITE' ? 'Book now' : 'View website'];
            }
        }

        $key = "meta:form:{$account->id}:{$page->id}:".hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        if ($form = Cache::get($key)) {
            return response()->json(['data' => $form]);
        }
        $unknown = 'Publication is unconfirmed. Refresh the form list and check this Page before trying again.';
        if (!Cache::add($key.':pending', true, 300)) {
            return response()->json(['message' => $unknown], 409);
        }
        try {
            $response = Http::withToken($page->access_token)->timeout(18)->post(
                MetaGraph::BASE_URL.'/'.rawurlencode($page->provider_id).'/leadgen_forms', $body
            );
        } catch (Throwable) {
            return response()->json(['message' => $unknown], 502);
        }
        if ($response->clientError()) {
            Cache::forget($key.':pending');
            $message = match ((int) $response->json('error.code')) {
                10, 190, 200 => 'Reconnect the Page with form creation access. Ask your admin to enable pages_manage_ads in Meta and WapHub.',
                4, 17, 32, 613 => 'Meta is limiting requests. Try again later.',
                default => 'Meta declined this form. Check the Page permissions, privacy policy, questions and optional verification settings.',
            };
            return response()->json(['message' => $message], 422);
        }
        $id = $response->json('id');
        if (!$response->successful() || !is_scalar($id) || !preg_match('/^[1-9][0-9]{0,63}$/D', (string) $id)) {
            return response()->json(['message' => $unknown], 502);
        }
        $form = ['id' => (string) $id, 'name' => $body['name'], 'status' => 'CREATED'];
        Cache::put($key, $form, 3600);
        Cache::forget($key.':pending');

        return response()->json(['data' => $form], 201);
    }
}
