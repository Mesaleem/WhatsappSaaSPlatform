<?php

namespace App\Services\Leads;

use App\Models\Account;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\Lead;
use App\Models\MessageBatch;
use App\Services\Batches\BatchException;
use App\Services\Batches\MessageBatchService;
use App\Services\Batches\RecipientFileParser;
use App\Services\Access\AccessControlService;
use App\Services\WhatsApp\SenderNumberResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class LeadFollowUp
{
    public const KIND = 'lead_followup';

    public function included(Account $account): bool
    {
        $access = app(AccessControlService::class);
        return $account->modules_from_plan && $account->currentSubscription?->engine_type === 'qr'
            && $account->hasModuleEnabled('meta_ads') && $account->hasModuleEnabled('lead_crm')
            && $access->canTenant($account, 'ads') && $access->canTenant($account, 'crm');
    }

    // The current CRM contact must still belong to this form submission and phone.
    // A conversion on any other lead for that contact also excludes the number.
    public function eligible(int $accountId): Builder
    {
        return Lead::query()->where('leads.account_id', $accountId)->where('leads.provider', 'meta')
            ->join('crm_leads as linked', 'linked.capture_lead_id', '=', 'leads.id')
            ->where('linked.account_id', $accountId)
            ->join('contacts as recipient', 'recipient.id', '=', 'linked.contact_id')
            ->where('recipient.account_id', $accountId)
            ->whereColumn('recipient.phone_number', 'leads.lead_phone')
            ->where('recipient.marketing_opt_in', true)->whereNull('recipient.opted_out_at')
            ->whereNotExists(fn ($q) => $q->from('crm_leads as won')->where('won.account_id', $accountId)
                ->whereColumn('won.contact_id', 'recipient.id')->where('won.status', CrmLead::STATUS_CONVERTED))
            ->whereNotExists(fn ($q) => $q->from('crm_deals as deals')->where('deals.account_id', $accountId)
                ->whereColumn('deals.contact_id', 'recipient.id')->where('deals.status', CrmDeal::STATUS_WON));
    }

    public function stillEligible(MessageBatch $batch, string $phone): bool
    {
        $account = Account::find($batch->account_id);
        return $account && $account->currentSubscription?->engine_type === 'qr'
            && $account->hasModuleEnabled('lead_crm') && ($this->included($account) || $account->hasModuleEnabled('send_alert'))
            && $this->eligible($account->id)->where('leads.lead_phone', $phone)->exists();
    }

    public function handle(Request $request, Account $account, Builder $filtered): JsonResponse
    {
        $data = $request->validate([
            'mode' => 'required|in:preview,send',
            'audience' => 'required|in:selected,all',
            'ids' => 'required_if:audience,selected|array|min:1|max:5000',
            'ids.*' => 'integer|min:1|distinct',
            'search' => 'nullable|string|max:255',
            'token' => 'required_if:mode,send|uuid',
            'text' => 'required_if:mode,send|string|max:4096',
            'image_path' => ['nullable', 'string', 'regex:~^social-media/'.$account->id.'/[a-f0-9-]{36}\.(jpg|jpeg|png|webp)$~iD'],
        ]);
        if ($account->currentSubscription?->engine_type !== 'qr') {
            return response()->json(['message' => 'This follow-up requires a QR WhatsApp plan.'], 422);
        }
        abort_unless($this->included($account) || $account->hasModuleEnabled('send_alert'), 403, 'Lead follow-up requires Ads + CRM or bulk messaging access.');
        $sender = app(SenderNumberResolver::class)->activeNumbers($account)->firstWhere('is_default', true);
        if (!$sender) {
            return response()->json(['message' => 'Connect the default business number in WhatsApp Setup first.'], 422);
        }
        if ($data['audience'] === 'selected') {
            $filtered->whereIn('leads.id', $data['ids']);
        }
        $phones = $this->eligible($account->id)
            ->whereIn('leads.id', $filtered->reorder()->select('leads.id')->toBase())
            ->where('leads.lead_phone', '<>', (string) $sender->phone_number)
            ->select('leads.lead_phone')->distinct()->orderBy('leads.lead_phone')
            ->limit(RecipientFileParser::MAX_ROWS + 1)->pluck('leads.lead_phone');
        if (count($phones) > RecipientFileParser::MAX_ROWS) {
            return response()->json(['message' => 'Narrow the filters to 5,000 recipients or fewer.'], 422);
        }
        $phones = $phones->filter(fn ($phone) => preg_match('/^[1-9]\d{7,14}$/', (string) $phone))->values()->all();
        $fingerprint = hash('sha256', json_encode([$sender->id, $sender->phone_number, $phones], JSON_THROW_ON_ERROR));
        $prefix = 'lead-follow-up:'.$account->id.':'.$request->user()->id.':';
        if ($data['mode'] === 'preview') {
            $token = (string) Str::uuid();
            Cache::put($prefix.$token, $fingerprint, 600);
            return response()->json(['count' => count($phones), 'token' => $token, 'sender' => $sender->phone_number]);
        }
        $url = null;
        if ($path = $data['image_path'] ?? null) {
            if (mb_strlen($data['text']) > 1024 || !Storage::disk(config('social.media.disk', 'public'))->exists($path)) {
                return response()->json(['message' => 'Upload a valid photo and use a caption of up to 1,024 characters.'], 422);
            }
            $url = rtrim(config('app.url'), '/').'/api/media/social/'.$path;
        }
        $key = $prefix.$data['token'];
        if (!$phones || Cache::get($key) !== $fingerprint || !Cache::add($key.':used', true, 660)) {
            return response()->json(['message' => 'The audience changed or this preview expired or was used. Preview again before sending.'], 409);
        }
        try {
            $batch = app(MessageBatchService::class)->create($account, $request->user(), ['phones' => $phones], '', [
                'kind' => self::KIND, 'title' => 'Lead follow-up · '.Str::limit($data['text'], 70),
                'message_text' => $data['text'], 'media_url' => $url, 'sender_number_ids' => [$sender->id],
                'batch_size' => MessageBatch::MAX_BATCH_SIZE, 'interval_minutes' => 0,
            ]);
        } catch (BatchException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }
        return response()->json(['batch_id' => $batch->id, 'count' => $batch->total], 201);
    }
}
