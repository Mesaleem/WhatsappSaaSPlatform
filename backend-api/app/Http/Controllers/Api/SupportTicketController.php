<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use App\Models\User;
use App\Services\Mail\SystemMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Customer support (owner request 2026-10-18). A complaint is raised from the website chatbot
 * (anyone) or the dashboard (a signed-in user); the Super Admin works through the queue and
 * replies; the customer follows it by complaint ID + email (website) or on the Help & Support page.
 *
 * Public (no login, rate limited):
 *   POST /api/public/support-tickets           raise          -> {code}
 *   POST /api/public/support-tickets/track     {code, email}  -> the ticket and its replies
 *   POST /api/public/support-tickets/reply     {code, email, body}
 * Signed in:
 *   GET|POST /api/support/tickets, GET /api/support/tickets/{code}, POST /api/support/tickets/{code}/replies
 *   A user sees their account's tickets (a user without an account: their own).
 * Super Admin:
 *   GET /api/admin/support-tickets?status=&q=, GET /summary, GET /{id}, POST /{id}/replies, PATCH /{id}
 *
 * Emails: the customer gets the complaint ID, and every support reply; every Super Admin gets
 * new complaints and customer replies (plus an in-app notification). Mail is best effort.
 */
class SupportTicketController extends Controller
{
    public function __construct(private readonly SystemMailer $mailer)
    {
    }

    // ---------------------------------------------------------------- public (website)

    public function publicStore(Request $request): JsonResponse
    {
        $data = $request->validate($this->ticketRules() + [
            'name' => ['required', 'string', 'max:191'],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9\s\-]{6,20}$/'],
            // Honeypot: a hidden field real visitors never fill.
            'website' => ['prohibited'],
        ], ['phone.regex' => 'Enter a valid phone number, for example +91 98765 43210.']);

        // A signed-in visitor's complaint is linked to their account, so it shows on Help & Support too.
        $user = $request->user('sanctum');
        $ticket = $this->open($data, 'website_chat', $user instanceof User ? $user : null);

        return response()->json([
            'message' => 'Your complaint has been registered. Your complaint ID is '.$ticket->code.'. We have emailed it to '.$ticket->email.'.',
            'data' => ['code' => $ticket->code, 'status' => $ticket->status],
        ], 201);
    }

    public function publicTrack(Request $request): JsonResponse
    {
        $ticket = $this->findPublic($request);

        return response()->json(['data' => $ticket->toPublicArray()]);
    }

    public function publicReply(Request $request): JsonResponse
    {
        $ticket = $this->findPublic($request);
        $body = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']])['body'];

        $this->customerReply($ticket, $body, $ticket->name, null);

        return response()->json(['message' => 'Reply sent.', 'data' => $ticket->fresh('replies')->toPublicArray()]);
    }

    // ---------------------------------------------------------------- signed-in user

    public function index(Request $request): JsonResponse
    {
        $tickets = $this->ownTickets($request->user())->withCount('replies')->orderByDesc('updated_at')->limit(100)->get()
            ->map(fn (SupportTicket $t) => [
                'code' => $t->code, 'subject' => $t->subject, 'category' => $t->category,
                'category_label' => SupportTicket::CATEGORIES[$t->category] ?? $t->category,
                'status' => $t->status, 'replies_count' => $t->replies_count,
                'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $tickets, 'categories' => SupportTicket::CATEGORIES]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate($this->ticketRules() + [
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9\s\-]{6,20}$/'],
        ], ['phone.regex' => 'Enter a valid phone number, for example +91 98765 43210.']);

        $ticket = $this->open($data + ['name' => $user->name, 'email' => $user->email], 'dashboard', $user);

        return response()->json([
            'message' => 'Complaint '.$ticket->code.' registered. Our support team will reply here and by email.',
            'data' => $ticket->fresh('replies')->toPublicArray(),
        ], 201);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        return response()->json(['data' => $this->ownTicket($request->user(), $code)->toPublicArray()]);
    }

    public function reply(Request $request, string $code): JsonResponse
    {
        $user = $request->user();
        $ticket = $this->ownTicket($user, $code);
        $body = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']])['body'];

        $this->customerReply($ticket, $body, $user->name, $user->id);

        return response()->json(['message' => 'Reply sent.', 'data' => $ticket->fresh('replies')->toPublicArray()]);
    }

    // ---------------------------------------------------------------- Super Admin

    public function adminIndex(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in([...SupportTicket::STATUSES, 'pending', 'all'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $f['status'] ?? 'pending';

        $page = SupportTicket::query()->with('account:id,company_name')->withCount('replies')
            ->when($status === 'pending', fn ($q) => $q->whereIn('status', ['open', 'in_progress']))
            ->when(in_array($status, SupportTicket::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($f['q'] ?? null, function ($q, $term) {
                $like = '%'.$term.'%';
                $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('email', 'like', $like)->orWhere('name', 'like', $like)->orWhere('subject', 'like', $like));
            })
            // Waiting for support first, then the most recently active.
            ->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'in_progress' THEN 1 ELSE 2 END")
            ->orderByDesc('updated_at')
            ->paginate(20);

        return response()->json($page->toArray() + ['counts' => $this->counts(), 'categories' => SupportTicket::CATEGORIES]);
    }

    /** For the Super Admin dashboard: what is waiting, at a glance. */
    public function summary(): JsonResponse
    {
        $latest = SupportTicket::query()->with('account:id,company_name')->where('status', 'open')
            ->orderBy('updated_at')->limit(5)->get()
            ->map(fn (SupportTicket $t) => $this->adminRow($t));

        return response()->json(['counts' => $this->counts(), 'waiting' => $latest]);
    }

    public function adminShow(int $id): JsonResponse
    {
        $ticket = SupportTicket::query()->with(['replies', 'account:id,company_name'])->findOrFail($id);

        return response()->json(['data' => $this->adminRow($ticket) + ['replies' => $ticket->toPublicArray()['replies'], 'description' => $ticket->description]]);
    }

    public function adminReply(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
            'status' => ['nullable', Rule::in(SupportTicket::STATUSES)],
        ]);
        $admin = $request->user();
        $ticket = SupportTicket::query()->findOrFail($id);

        DB::transaction(function () use ($ticket, $data, $admin) {
            $ticket->replies()->create([
                'author_type' => SupportTicketReply::SUPPORT, 'user_id' => $admin->id, 'author_name' => $admin->name, 'body' => $data['body'],
            ]);
            $this->setStatus($ticket, $data['status'] ?? ($ticket->status === 'open' ? 'in_progress' : $ticket->status));
            $ticket->last_reply_at = now();
            $ticket->save();
        });

        $this->mailCustomer($ticket, $data['body']);

        return response()->json(['message' => 'Reply sent to '.$ticket->email.'.', 'data' => $this->adminShow($id)->getData(true)['data']]);
    }

    public function adminUpdate(Request $request, int $id): JsonResponse
    {
        $status = $request->validate(['status' => ['required', Rule::in(SupportTicket::STATUSES)]])['status'];
        $ticket = SupportTicket::query()->findOrFail($id);
        $changed = $ticket->status !== $status;
        $this->setStatus($ticket, $status);
        $ticket->save();

        if ($changed && in_array($status, ['resolved', 'closed'], true)) {
            $this->mailCustomer($ticket, $status === 'resolved'
                ? 'We have marked your complaint as resolved. If something is still not right, just reply and we will look at it again.'
                : 'Your complaint has been closed. If you need more help, raise a new complaint at any time.');
        }

        return response()->json(['message' => 'Status updated.', 'data' => $this->adminShow($id)->getData(true)['data']]);
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string, array<int, mixed>> */
    private function ticketRules(): array
    {
        return [
            'category' => ['required', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
        ];
    }

    /** @param array<string, mixed> $data */
    private function open(array $data, string $source, ?User $user): SupportTicket
    {
        $ticket = SupportTicket::query()->create([
            'code' => SupportTicket::newCode(),
            'account_id' => $user?->account_id,
            'user_id' => $user?->id,
            'name' => $data['name'],
            'email' => mb_strtolower(trim((string) $data['email'])),
            'phone' => $data['phone'] ?? null,
            'category' => $data['category'],
            'subject' => $data['subject'],
            'description' => $data['description'],
            'status' => 'open',
            'source' => $source,
        ]);

        $vars = $this->vars($ticket) + ['ticket_message' => $ticket->description];
        $this->mailer->send('support.ticket_received', $ticket->email, $vars, [], $ticket->account_id, $ticket->name);

        $admins = $this->mailer->superAdmins();
        $company = $ticket->account_id ? (Account::query()->whereKey($ticket->account_id)->value('company_name') ?: '-') : 'Website visitor';
        foreach ($admins as $admin) {
            if ($admin->email) {
                $this->mailer->send('support.ticket_admin', $admin->email, $vars + [
                    'email' => $ticket->email, 'phone' => $ticket->phone ?: '-', 'company' => $company,
                    'admin_url' => $this->mailer->url('/admin/support'),
                ], [], null, $admin->name);
            }
        }
        $this->mailer->notifyUsers($admins, 'New complaint '.$ticket->code.': '.$ticket->subject, mb_substr($ticket->description, 0, 250), 'system', '/admin/support');

        return $ticket;
    }

    private function customerReply(SupportTicket $ticket, string $body, string $name, ?int $userId): void
    {
        if ($ticket->status === 'closed') {
            abort(response()->json(['message' => 'This complaint is closed. Please raise a new complaint.'], 422));
        }

        DB::transaction(function () use ($ticket, $body, $name, $userId) {
            $ticket->replies()->create(['author_type' => SupportTicketReply::CUSTOMER, 'user_id' => $userId, 'author_name' => $name, 'body' => $body]);
            // A customer reply puts the complaint back in front of support (also a resolved one).
            $this->setStatus($ticket, 'open');
            $ticket->last_reply_at = now();
            $ticket->save();
        });

        $admins = $this->mailer->superAdmins();
        foreach ($admins as $admin) {
            if ($admin->email) {
                $this->mailer->send('support.ticket_customer_reply', $admin->email, $this->vars($ticket) + [
                    'name' => $name, 'ticket_message' => $body, 'admin_url' => $this->mailer->url('/admin/support'),
                ], [], null, $admin->name);
            }
        }
        $this->mailer->notifyUsers($admins, $name.' replied on complaint '.$ticket->code, mb_substr($body, 0, 250), 'system', '/admin/support');
    }

    private function mailCustomer(SupportTicket $ticket, string $message): void
    {
        $this->mailer->send('support.ticket_reply', $ticket->email, $this->vars($ticket) + ['ticket_message' => $message], [], $ticket->account_id, $ticket->name);
        if ($ticket->user_id) {
            $user = User::query()->find($ticket->user_id);
            if ($user) {
                $this->mailer->notifyUsers([$user], 'Support replied on complaint '.$ticket->code, mb_substr($message, 0, 250), 'system', '/support');
            }
        }
    }

    private function setStatus(SupportTicket $ticket, string $status): void
    {
        $ticket->status = $status;
        $ticket->resolved_at = in_array($status, ['resolved', 'closed'], true) ? ($ticket->resolved_at ?? now()) : null;
        // Saving with no other change still moves updated_at, so the queue shows the latest activity.
        $ticket->updated_at = now();
    }

    /** @return array<string, string> */
    private function vars(SupportTicket $ticket): array
    {
        return [
            'name' => $ticket->name,
            'ticket_code' => $ticket->code,
            'ticket_subject' => $ticket->subject,
            'ticket_category' => SupportTicket::CATEGORIES[$ticket->category] ?? $ticket->category,
            'ticket_status' => ucfirst(str_replace('_', ' ', $ticket->status)),
            'track_url' => $this->mailer->url('/support/track?code='.$ticket->code),
        ];
    }

    private function findPublic(Request $request): SupportTicket
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:16'],
            'email' => ['required', 'email', 'max:191'],
        ]);
        // ID AND email: a complaint ID alone (it may be shared, or guessed) never shows a complaint.
        $ticket = SupportTicket::query()->with('replies')
            ->where('code', mb_strtoupper(trim($data['code'])))
            ->where('email', mb_strtolower(trim($data['email'])))
            ->first();

        if ($ticket === null) {
            abort(response()->json(['message' => 'No complaint matches this complaint ID and email. Check both and try again.'], 404));
        }

        return $ticket;
    }

    private function ownTickets(User $user)
    {
        return SupportTicket::query()->when(
            $user->account_id,
            fn ($q) => $q->where('account_id', $user->account_id),
            fn ($q) => $q->where('user_id', $user->id),
        );
    }

    private function ownTicket(User $user, string $code): SupportTicket
    {
        return $this->ownTickets($user)->with('replies')->where('code', mb_strtoupper($code))->firstOrFail();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $byStatus = SupportTicket::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $counts = [];
        foreach (SupportTicket::STATUSES as $s) {
            $counts[$s] = (int) ($byStatus[$s] ?? 0);
        }
        $counts['pending'] = $counts['open'] + $counts['in_progress'];

        return $counts;
    }

    /** @return array<string, mixed> */
    private function adminRow(SupportTicket $t): array
    {
        return [
            'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'email' => $t->email, 'phone' => $t->phone,
            'account' => $t->account ? ['id' => $t->account->id, 'company_name' => $t->account->company_name] : null,
            'category' => $t->category, 'category_label' => SupportTicket::CATEGORIES[$t->category] ?? $t->category,
            'subject' => $t->subject, 'status' => $t->status, 'source' => $t->source,
            'replies_count' => $t->replies_count ?? $t->replies()->count(),
            'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }
}
