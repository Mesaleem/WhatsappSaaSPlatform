<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdCampaign;
use App\Models\AgentCommission;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\MessageDispatchLog;
use App\Models\SocialAccount;
use App\Models\WhatsAppSession;
use App\Support\Observability\BackupMonitor;
use App\Support\Observability\ReadinessProbe;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OperationsController extends Controller
{
    use ResolvesTenantAccount;

    private function setupFor($accounts): array
    {
        $ids = $accounts->pluck('id');
        $assets = SocialAccount::whereIn('account_id', $ids)->get()
            ->filter(fn ($item) => $item->connectionStatus() === 'connected')->groupBy('account_id');
        $connected = WhatsAppSession::whereIn('account_id', $ids)->where('status', 'connected')->pluck('account_id');
        $checks = [];
        foreach ($accounts as $account) {
            $types = ($assets[$account->id] ?? collect())->pluck('asset_type');
            $checks[$account->id] = array_filter([
                'WhatsApp' => $account->hasModuleEnabled('whatsapp_setup') ? $connected->contains($account->id) : null,
                'Facebook Page' => $account->hasModuleEnabled('social_accounts') ? $types->contains('facebook_page') : null,
                'Ad account' => $account->hasModuleEnabled('meta_ads') ? $types->contains('meta_ad_account') : null,
            ], fn ($value) => $value !== null);
        }
        return $checks;
    }

    public function setup(Request $request)
    {
        $target = $this->requireTargetAccount($request);
        return response()->json(['checks' => $this->setupFor(collect([$target]))[$target->id]]);
    }

    public function index(Request $request)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $request->validate(['month' => 'sometimes|date_format:Y-m', 'search' => 'nullable|string|max:100']);
        $month = $request->input('month', now('Asia/Kolkata')->format('Y-m'));
        $start = Carbon::createFromFormat('!Y-m', $month, 'Asia/Kolkata');
        $end = $start->copy()->addMonth()->utc();
        $clients = Account::where('account_type', 'client')
            ->when($request->filled('search'), fn ($query) => $query->where('company_name', 'like', '%'.$request->input('search').'%'))
            ->orderBy('id')->paginate(12);
        $ids = $clients->getCollection()->pluck('id');
        $checks = $this->setupFor($clients->getCollection());
        $costs = DB::table('client_monthly_costs')->whereIn('account_id', $ids)->where('month', $month)->pluck('amount', 'account_id');
        $paid = Invoice::whereIn('account_id', $ids)->where('currency', 'INR')->where('status', 'paid')
            ->where('paid_at', '>=', $start->utc())->where('paid_at', '<', $end);
        $revenue = (clone $paid)->selectRaw('account_id, SUM(total_amount) as total')->groupBy('account_id')->pluck('total', 'account_id');
        $fees = AgentCommission::whereIn('invoice_id', $paid->select('id'))->where('status', 'confirmed')
            ->selectRaw('customer_account_id, SUM(amount) as total')->groupBy('customer_account_id')->pluck('total', 'customer_account_id');

        $errors = [
            'messages' => MessageDispatchLog::where('status', 'failed')->where('created_at', '>=', now()->subDay()),
            'lead_alerts' => Lead::where('created_at', '>=', now()->subDay())
                ->where(fn ($q) => $q->whereNotNull('tenant_notify_error')->orWhereNotNull('lead_welcome_error')),
            'ads' => AdCampaign::whereNotNull('last_provider_error')->where('last_provider_error_at', '>=', now()->subDay()),
        ];
        $totals = ['queued_failures' => DB::table('failed_jobs')->count()];
        $failures = [];
        foreach ($errors as $kind => $query) {
            $totals[$kind] = (clone $query)->count();
            $failures[$kind] = $query->whereIn('account_id', $ids)->selectRaw('account_id, COUNT(*) as n')
                ->groupBy('account_id')->pluck('n', 'account_id');
        }

        $clients->through(function ($client) use ($checks, $revenue, $costs, $fees, $failures) {
            $id = $client->id;
            $cost = $costs[$id] ?? null;
            $income = $revenue[$id] ?? 0;
            $fee = $fees[$id] ?? 0;

            return [
                'id' => $id, 'company' => $client->company_name, 'cost' => $cost,
                'paid' => $income, 'commission' => $fee,
                'margin' => $cost === null ? null : round($income - $fee - $cost, 2),
                'pending' => array_keys(array_filter($checks[$id], fn ($done) => !$done)),
                'failures' => array_map(fn ($counts) => $counts[$id] ?? 0, $failures),
            ];
        });
        $pending = AgentCommission::where('status', 'pending')->with(['agentAccount:id,company_name', 'customerAccount:id,company_name', 'invoice:id,currency'])
            ->oldest('id')->limit(20)->get()->map(fn ($row) => [
                'id' => $row->id, 'invoice' => $row->invoice_id, 'agent' => $row->agentAccount?->company_name,
                'customer' => $row->customerAccount?->company_name, 'amount' => $row->amount, 'currency' => $row->invoice?->currency,
            ]);
        $beat = Cache::get(ReadinessProbe::HEARTBEAT_KEY);
        return response()->json([
            'clients' => $clients, 'month' => $month, 'pending' => $pending, 'errors' => $totals,
            'heartbeat' => $beat ? time() - (int) $beat : null, 'backup' => BackupMonitor::status(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function cost(Request $request, int $id)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        Account::where('account_type', 'client')->findOrFail($id);
        $data = $request->validate(['month' => 'required|date_format:Y-m', 'amount' => 'required|numeric|decimal:0,2|min:0|max:999999999999']);
        DB::table('client_monthly_costs')->upsert([[
            ...$data, 'account_id' => $id, 'entered_by_user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]], ['account_id', 'month'], ['amount', 'entered_by_user_id', 'updated_at']);
        return response()->noContent();
    }

    public function review(Request $request, int $id)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $data = $request->validate(['decision' => 'required|in:confirmed,rejected', 'note' => 'required|string|max:500']);
        DB::transaction(function () use ($id, $data, $request) {
            $entry = AgentCommission::lockForUpdate()->findOrFail($id);
            abort_unless($entry->status === 'pending' && $entry->invoice?->isPaid(), 409, 'Refresh to see the latest payment status.');
            $entry->forceFill([
                'status' => $data['decision'], 'review_note' => $data['note'],
                'reviewed_by_user_id' => $request->user()->id, 'reviewed_at' => now(),
            ])->save();
        });
        return response()->noContent();
    }
}
