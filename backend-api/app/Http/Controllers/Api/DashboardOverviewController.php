<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdCampaignDailyMetric;
use App\Models\AgentCommission;
use App\Models\ContactMessage;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionChargeItem;
use App\Models\Collections\CollectionPayment;
use App\Models\CreditAccount;
use App\Models\CrmLead;
use App\Models\Education\EducationAttendance;
use App\Models\Education\EducationGroup;
use App\Models\Education\EducationStudent;
use App\Models\Invoice;
use App\Models\MessageDispatchLog;
use App\Models\Plan;
use App\Models\QuotaRequest;
use App\Models\User;
use App\Models\WhatsAppFlow;
use App\Models\WhatsAppFlowSession;
use App\Services\Access\AccessControlService;
use App\Services\Education\EducationEnquiryService;
use App\Services\Education\EducationFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/dashboard/overview — the role- and plan-aware part of the Dashboard
 * in one request (2026-10-12):
 *
 *  - platform (Super Admin, no client selected): what needs attention
 *    (pending invoices, quota requests, website messages, plans expiring in 7
 *    days), clients per plan, and the busiest clients.
 *  - agent (an Agent viewing its own account): its clients, commission, and
 *    its clients' expiring plans / pending invoices.
 *  - tenant (a client, or a client a Super Admin/Agent selected): only the
 *    widgets its PLAN includes — CRM, Journeys, AI credits, Ads — with the
 *    capability map so the page can hide the rest.
 *
 * Runs behind tenant.isolation, which resolves `account_id` (and enforces
 * an Agent's ownership of a selected client). Read-only aggregates.
 */
class DashboardOverviewController extends Controller
{
    public function __construct(private readonly AccessControlService $access)
    {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $accountId = $request->attributes->get('account_id');
        $isSuperAdmin = (bool) $request->attributes->get('is_super_admin');

        if ($isSuperAdmin && ! $accountId) {
            return response()->json(['scope' => 'platform', 'platform' => $this->platform()]);
        }

        $account = Account::with('currentSubscription')->find($accountId);
        abort_unless($account, 404, 'Account not found.');

        $payload = ['scope' => 'tenant', 'tenant' => $this->tenant($account)];

        // An Agent on its own account also gets its business overview.
        if ($account->account_type === 'agent' && (int) $user->account_id === (int) $account->id) {
            $payload['agent'] = $this->agent($account);
        }

        return response()->json($payload);
    }

    /** The built-in plans on sale (2026-12-02 owner decision), in the order shown; Custom and the trial follow. */
    private const PLANS_ON_OFFER = ['starter' => 'Starter', 'education' => 'Education', 'meta_ads_crm' => 'Ads + CRM'];

    /** @return array<string, mixed> */
    private function platform(): array
    {
        $now = now();

        // 2026-12-02 (owner): the plans on offer are Starter, Education, Ads + CRM, Custom (any client-specific
        // plan) and the Free Trial. A client counts under the plan of its latest paid invoice (clients only).
        $latestPaid = Invoice::query()
            ->select('invoices.account_id', DB::raw('MAX(invoices.id) as id'))
            ->join('accounts', 'accounts.id', '=', 'invoices.account_id')
            ->where('accounts.account_type', 'client')
            ->where('invoices.status', 'paid')
            ->whereNotNull('invoices.plan_key')
            ->groupBy('invoices.account_id');
        $byKey = Invoice::query()
            ->joinSub($latestPaid, 'latest', fn ($j) => $j->on('invoices.id', '=', 'latest.id'))
            ->select('invoices.plan_key', DB::raw('COUNT(*) as clients'))
            ->groupBy('invoices.plan_key')
            ->pluck('clients', 'plan_key');
        $clients = Account::where('account_type', 'client')->count();

        $catalog = Plan::query()->get(['slug', 'label', 'account_id', 'is_active']);
        $customKeys = $catalog->whereNotNull('account_id')->pluck('slug')->all();
        $count = fn (array $keys) => (int) collect($keys)->sum(fn ($k) => (int) ($byKey[$k] ?? 0));
        $label = fn (string $slug, string $fallback) => $catalog->whereNull('account_id')->firstWhere('slug', $slug)?->label ?? $fallback;

        $split = [];
        foreach (self::PLANS_ON_OFFER as $slug => $fallback) {
            $split[] = ['plan_key' => $slug, 'label' => $label($slug, $fallback), 'clients' => $count([$slug])];
        }
        $split[] = ['plan_key' => 'custom', 'label' => 'Custom', 'clients' => $count($customKeys)];
        $split[] = ['plan_key' => Plan::TRIAL_SLUG, 'label' => $label(Plan::TRIAL_SLUG, 'Free Trial').' (14 days)', 'clients' => $count([Plan::TRIAL_SLUG])];
        $counted = array_sum(array_column($split, 'clients'));
        // Clients still on a retired plan until their renewal: shown only while there are any.
        $old = max(0, $byKey->sum() - $counted);
        if ($old > 0) {
            $split[] = ['plan_key' => 'retired', 'label' => 'Old plans (move at renewal)', 'clients' => $old];
        }
        $split[] = ['plan_key' => null, 'label' => 'No plan bought yet', 'clients' => max(0, $clients - $counted - $old)];

        $top = MessageDispatchLog::query()
            ->select('account_id', DB::raw('COUNT(*) as messages'))
            ->where('created_at', '>=', $now->copy()->subDays(30))
            ->whereNotNull('account_id')
            ->groupBy('account_id')
            ->orderByDesc('messages')
            ->limit(5)
            ->get();
        $names = Account::whereIn('id', $top->pluck('account_id'))->pluck('company_name', 'id');

        return [
            'attention' => [
                'pending_invoices' => Invoice::where('status', 'pending')->count(),
                'quota_requests' => QuotaRequest::where('status', 'pending')->count(),
                'contact_messages' => ContactMessage::whereNull('handled_at')->count(),
                'expiring_7d' => $this->expiringQuery()->count(),
            ],
            'plan_split' => $split,
            'top_clients' => $top->map(fn ($r) => [
                'account_id' => (int) $r->account_id,
                'company_name' => $names[$r->account_id] ?? '—',
                'messages_30d' => (int) $r->messages,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function agent(Account $agent): array
    {
        $clientIds = Account::where('agent_id', $agent->id)->pluck('id');
        $monthStart = now()->startOfMonth();

        return [
            'clients_total' => $clientIds->count(),
            'clients_active' => Account::whereIn('id', $clientIds)->get()->filter(fn (Account $a) => $a->hasActiveSubscription())->count(),
            'commission_month' => round((float) AgentCommission::where('agent_account_id', $agent->id)->where('status', 'confirmed')->where('created_at', '>=', $monthStart)->sum('amount'), 2),
            'commission_total' => round((float) AgentCommission::where('agent_account_id', $agent->id)->where('status', 'confirmed')->sum('amount'), 2),
            'pending_invoices' => Invoice::whereIn('account_id', $clientIds)->where('status', 'pending')->count(),
            'messages_30d' => MessageDispatchLog::whereIn('account_id', $clientIds)->where('created_at', '>=', now()->subDays(30))->count(),
            'expiring' => $this->expiringQuery()->whereIn('id', $clientIds)->with('currentSubscription')->limit(10)->get()
                ->map(fn (Account $a) => [
                    'account_id' => $a->id,
                    'company_name' => $a->company_name,
                    'expires_at' => $a->currentSubscription?->expires_at?->toIso8601String(),
                ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function tenant(Account $account): array
    {
        $caps = $this->access->capabilityMapForAccount($account);
        $sub = $account->currentSubscription;
        $planKey = Invoice::where('account_id', $account->id)->where('status', 'paid')->orderByDesc('paid_at')->orderByDesc('id')->value('plan_key');
        $plan = $planKey ? Plan::where('slug', $planKey)->first(['slug', 'label']) : null;

        $data = [
            'account_id' => $account->id,
            'plan' => $plan ? ['key' => $plan->slug, 'label' => $plan->label] : null,
            'subscription' => $sub ? [
                'status' => $sub->status,
                'billing_model' => $sub->billing_model,
                'engine_type' => $sub->engine_type,
                'expires_at' => $sub->expires_at?->toIso8601String(),
                'messages_left' => $sub->billing_model === 'unlimited' || $sub->total_allocated_messages === null
                    ? null
                    : max(0, (int) $sub->total_allocated_messages - (int) $sub->used_messages),
            ] : null,
            'capabilities' => $caps,
        ];

        if (! empty($caps['crm'])) {
            $byStatus = CrmLead::where('account_id', $account->id)->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');
            $data['crm'] = [
                'total' => (int) $byStatus->sum(),
                'new' => (int) ($byStatus[CrmLead::STATUS_NEW] ?? 0),
                'contacted' => (int) ($byStatus[CrmLead::STATUS_CONTACTED] ?? 0),
                'converted' => (int) ($byStatus[CrmLead::STATUS_CONVERTED] ?? 0),
                'new_7d' => CrmLead::where('account_id', $account->id)->where('created_at', '>=', now()->subDays(7))->count(),
            ];
        }

        if (! empty($caps['journey_automation'])) {
            $data['journeys'] = [
                'active' => WhatsAppFlow::where('account_id', $account->id)->where('is_active', true)->count(),
                'total' => WhatsAppFlow::where('account_id', $account->id)->count(),
                'running' => WhatsAppFlowSession::where('account_id', $account->id)->whereIn('status', [WhatsAppFlowSession::STATUS_ACTIVE, WhatsAppFlowSession::STATUS_WAITING])->count(),
                'completed_30d' => WhatsAppFlowSession::where('account_id', $account->id)->where('status', WhatsAppFlowSession::STATUS_COMPLETED)->where('updated_at', '>=', now()->subDays(30))->count(),
            ];
        }

        if (! empty($caps['ai'])) {
            $credits = CreditAccount::where('account_id', $account->id)->first();
            $data['ai'] = [
                'available' => $credits ? $credits->available() : 0,
                'balance' => $credits ? (int) $credits->balance : 0,
            ];
        }

        if (! empty($caps['ads'])) {
            $metrics = AdCampaignDailyMetric::where('account_id', $account->id)->where('metric_date', '>=', now()->subDays(30)->toDateString());
            $spend = (float) (clone $metrics)->sum('spend');
            $leads = (int) (clone $metrics)->sum('leads');
            $data['ads'] = [
                'spend_30d' => round($spend, 2),
                'leads_30d' => $leads,
                'cpl_30d' => $leads > 0 ? round($spend / $leads, 2) : null,
            ];
        }

        // 2026-12-02 - the Education plan's own dashboard: students, today's attendance, fees owed, new enquiries.
        if (! empty($caps['industry_education'])) {
            $data['education'] = $this->education($account, ! empty($caps['billing_collections']));
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function education(Account $account, bool $withFees): array
    {
        $id = $account->id;
        $today = now()->toDateString();
        $byStatus = EducationStudent::where('account_id', $id)->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');
        $attendance = EducationAttendance::where('account_id', $id)->where('attendance_date', $today)
            ->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');
        $marked = (int) $attendance->sum();
        $attended = (int) collect(EducationAttendance::ATTENDED)->sum(fn ($s) => (int) ($attendance[$s] ?? 0));

        $enquiries = CrmLead::where('account_id', $id)->where('attribution->channel', EducationEnquiryService::CHANNEL);

        $out = [
            'students_active' => (int) ($byStatus['active'] ?? 0),
            'students_total' => (int) $byStatus->sum(),
            'batches' => EducationGroup::where('account_id', $id)->where('status', 'active')->count(),
            'attendance_today' => [
                'marked' => $marked,
                'present' => $attended,
                'absent' => (int) ($attendance['absent'] ?? 0),
                'rate' => $marked > 0 ? round($attended * 100 / $marked, 1) : null,
            ],
            'enquiries_new' => (clone $enquiries)->where('status', CrmLead::STATUS_NEW)->count(),
            'enquiries_30d' => (clone $enquiries)->where('created_at', '>=', now()->subDays(30))->count(),
        ];

        if ($withFees) {
            $itemIds = CollectionChargeItem::query()->forAccount($id)->where('scope', EducationFeeService::SCOPE)->select('id');
            $assignments = CollectionChargeAssignment::query()->forAccount($id)->whereNull('cancelled_at')->whereIn('charge_item_id', $itemIds);
            $paidByAssignment = CollectionPayment::query()->where('account_id', $id)
                ->select('charge_assignment_id', DB::raw('SUM(amount) as paid'))->groupBy('charge_assignment_id');
            $rows = (clone $assignments)
                ->leftJoinSub($paidByAssignment, 'p', 'p.charge_assignment_id', '=', 'collection_charge_assignments.id')
                ->get(['collection_charge_assignments.amount_due', 'collection_charge_assignments.due_date', 'p.paid']);
            $outstanding = 0.0;
            $overdue = 0.0;
            $overdueCount = 0;
            foreach ($rows as $row) {
                $left = max(0.0, round((float) $row->amount_due - (float) $row->paid, 2));
                $outstanding += $left;
                $due = $row->getRawOriginal('due_date');
                if ($left > 0 && $due !== null && substr((string) $due, 0, 10) < $today) {
                    $overdue += $left;
                    $overdueCount++;
                }
            }
            $out['fees'] = [
                'outstanding' => round($outstanding, 2),
                'overdue' => round($overdue, 2),
                'overdue_count' => $overdueCount,
                'collected_month' => round((float) CollectionPayment::query()->where('account_id', $id)
                    ->whereIn('charge_assignment_id', (clone $assignments)->select('collection_charge_assignments.id'))
                    ->where('payment_date', '>=', now()->startOfMonth()->toDateString())->sum('amount'), 2),
            ];
        }

        return $out;
    }

    private function expiringQuery()
    {
        $now = now();

        return Account::query()->whereHas('currentSubscription', fn ($q) => $q->where('status', 'active')->whereBetween('expires_at', [$now, $now->copy()->addDays(7)]));
    }
}
