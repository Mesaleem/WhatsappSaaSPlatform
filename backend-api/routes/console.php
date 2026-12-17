<?php

use App\Jobs\ProcessKnowledgeDocumentJob;
use App\Jobs\PublishScheduledPostJob;
use App\Jobs\ReconcilePlanAccountsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call([\App\Support\Observability\BackupMonitor::class, 'check'])
    ->name('ops:backup-freshness')->hourly()->onOneServer()->withoutOverlapping(60);

/*
 * Phase 12 Task 1 — multi-instance scheduler rules.
 *
 * `schedule:run` may run on SEVERAL app instances at once (each has the crontab line). Two kinds of entry:
 *
 *  1. Singleton operations — a dispatcher, a sweeper, a settler, a provider poller. Running one on two
 *     instances in the same minute is wasted work at best and a double provider call / double alert at
 *     worst. These carry ->onOneServer(): one instance wins an atomic cache lock per tick. That needs a
 *     cache store that is SHARED by the instances and supports locks (`database`, `redis`, …) — NOT
 *     `array`/`file`; `php artisan ops:check-topology` reports it. ->withoutOverlapping() stays: it guards a
 *     slow run against the NEXT tick, onOneServer guards against another INSTANCE in the same tick.
 *
 *  2. Queue drains (`queue:work … --stop-when-empty --max-time=55`) — deliberately NOT onOneServer. A
 *     worker takes jobs through an atomic reservation, so any number of workers is safe by design and more
 *     than one is welcome; withoutOverlapping() merely avoids stacking a new minute-worker on a still-
 *     running one. Each names the connection whose retry_after outlives the longest job on that queue
 *     (config/queue.php `database_long`); see tests/Feature/QueueRetrySafetyTest and
 *     tests/Feature/SchedulerTopologyTest, which fail when either rule is broken by a new entry.
 */

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
// Auto-Budget Guard. Spec asked for "every 15-30 minutes" — 15 minutes
// chosen (the tighter end of that range) since the rule this guards
// against is uncontrolled ad spend; a shorter poll interval bounds the
// worst-case overspend window before an auto-pause fires. Laravel 11 has
// no app/Console/Kernel.php — this file (routes/console.php) is the
// framework's own replacement location for schedule registration.
// withoutOverlapping() guards against a slow Meta API response on one
// run still executing when the next 15-minute tick fires.
// Phase 10 Task 6 — the overlap mutex expires after 30 minutes (two ticks). The default is 24 HOURS: a
// run killed mid-way (deploy, OOM, container restart) would otherwise leave the guard switched off for a day.
Schedule::command('ads:check-performance-rules')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(30);

// Backfill reporting independently of the guard, including recently paused campaigns.
Schedule::command('ads:sync-history')
    ->hourlyAt(7)
    ->onOneServer()
    ->withoutOverlapping(120)
    ->runInBackground();

// Anti-Spam Bulk Dispatch -- SendWhatsAppTemplateJob is enqueued onto
// the 'database' connection's 'whatsapp-bulk' queue (never the app's
// default 'sync' connection -- see that Job's own docblock), so
// nothing drains it without this. `--stop-when-empty` processes every
// currently-due job then exits rather than running forever as a
// daemon -- there is no persistent queue-worker process defined
// anywhere in this repo (checked before choosing this design), so
// this scheduled command IS the worker: each minute's tick picks up
// whatever became due since the last one. --max-time=55 keeps one
// tick safely inside its own minute, on top of withoutOverlapping()
// below. This assumes `php artisan schedule:run` is already invoked
// once a minute by an external cron/deployment process -- the same
// pre-existing assumption ads:check-performance-rules above already
// depends on, not a new one introduced here.
Schedule::command('queue:work database --queue=whatsapp-bulk --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping();

// Phase 7 Task 1 — Journey temporal backbone. journeys:resume-due finds
// sessions whose `delay` has elapsed and queues one ResumeJourneySessionJob
// each on database:journeys; the worker line below drains that queue the
// same way the whatsapp-bulk worker above drains its own (same external
// `schedule:run` cron assumption, no new infrastructure). The session row
// is the source of truth and every job claims it atomically, so an
// overlapping tick, a duplicate job or a restarted worker cannot run a
// step twice.
Schedule::command('journeys:resume-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('queue:work database --queue=journeys --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping();

// Phase 5 fix P5-3 — settles (and refunds) group message batches whose job
// died without completing them. Same external `schedule:run` cron
// assumption as every entry above. Only batches past the stale thresholds
// in MessageDispatchLog are touched; each is re-checked under its row lock,
// so an overlapping or repeated run is harmless.
Schedule::command('group-dispatch:recover-stale')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 8 Task 3 — releases credit reservations whose caller-set expires_at
// has passed, so a caller that died between reserve and settle cannot
// strand credits. Reservations without an expiry are never touched; each
// release is an idempotent CreditService release under the credit-account
// lock, so an overlapping or repeated run is harmless. Same external
// `schedule:run` cron assumption as every entry above.
Schedule::command('credits:release-expired-reservations')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 8 Task 5 — completes AI usage charges whose ledger write failed
// in-line, and releases the credit holds of failed / abandoned AI
// operations. Idempotent (CreditService consume/release keys + conditional
// status updates); same `schedule:run` cron assumption as above.
Schedule::command('ai:settle-operations')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 8 Task 9 — knowledge-base document processing. Jobs are queued on
// database:knowledge by KnowledgeBaseService; the worker below drains them
// (same external `schedule:run` cron assumption as every entry above), and
// knowledge:recover-documents re-dispatches a lost job or a document whose
// worker died. Every job claims its document row atomically.
Schedule::command('queue:work '.ProcessKnowledgeDocumentJob::CONNECTION.' --queue=knowledge --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping();

Schedule::command('knowledge:recover-documents')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 9 Task 2 — social connection health. social:check-connections
// claims every connected social account whose last check attempt AND last
// confirmed status are older than SOCIAL_CONNECTION_CHECK_INTERVAL_MINUTES
// (default 60) and queues one CheckSocialConnectionJob each on
// database:social; the worker below drains it (same external
// `schedule:run` cron assumption as every entry above). Each row is
// claimed with a conditional UPDATE, so running every 15 minutes, an
// overlapping tick or several servers never check a connection twice
// within the interval.
Schedule::command('social:check-connections')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 9 Task 3 — scheduled organic publishing. social:publish-due claims
// due `scheduled` organic posts (one conditional UPDATE each, so a post is
// sent by at most one worker) and queues PublishScheduledPostJob on
// database:social, drained by the worker below.
Schedule::command('social:publish-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 9 Task 4 — organic post insights. social:refresh-insights queues
// RefreshPostInsightsJob (database:social) for published posts whose stored
// snapshot is missing or due; pages only read the stored snapshot.
Schedule::command('social:refresh-insights')
    ->everyThirtyMinutes()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('queue:work '.PublishScheduledPostJob::CONNECTION.' --queue=social --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping();

// F-5.1 — plan-bundle reconciliation. PlanManagementService::modify()
// queues ReconcilePlanAccountsJob on the named queue `plan-reconciliation`
// (default connection) whenever a plan's capability bundle changes; this
// worker drains it, same external `schedule:run` cron assumption as every
// entry above. No connection argument on purpose: it follows
// QUEUE_CONNECTION, like the dispatch does. Skipped under the `sync`
// driver (local development / tests), where the job already ran inline
// and there is nothing to drain.
Schedule::command('queue:work '.ReconcilePlanAccountsJob::resolveConnection().' --queue=plan-reconciliation --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping()
    ->when(fn (): bool => config('queue.default') !== 'sync');

// 2026-12-02 — Education alerts to parents (SendEducationAlertsJob, up to 300 s) run on their own
// `education` queue on the long-retry connection, so a long send is never handed to a second worker.
Schedule::command('queue:work '.\App\Jobs\SendEducationAlertsJob::resolveConnection().' --queue='.\App\Jobs\SendEducationAlertsJob::QUEUE.' --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping()
    ->when(fn (): bool => config('queue.default') !== 'sync');

// Phase 12 Task 2 (H2) — removes expired personal access tokens (older than SANCTUM_TOKEN_EXPIRATION_MINUTES plus a
// 24 h grace). An expired token is refused at authentication whether or not it has been pruned; this only keeps the
// table small. With the default (no expiration configured) nothing is pruned and no token is ever touched.
Schedule::command('sanctum:prune-expired --hours=24')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 12 Task 3 — scheduler heartbeat for GET /ready. onOneServer like every other non-drain entry (the heartbeat
// is a single shared cache key, so one writer per tick is enough). Cache only; no table.
Schedule::command('ops:scheduler-heartbeat')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

// Phase 12 Task 5 — operational data retention. Daily, off-peak. Deletes only when RETENTION_PRUNE_ENFORCE=true
// (config/retention.php); otherwise it counts and logs what it WOULD delete. Bounded per run (batch × max_batches per
// category), idempotent, and guarded against overlap two ways: onOneServer across instances, withoutOverlapping
// (120 min expiry, not the 24 h default) across ticks, plus a cache lock inside the pruner for manual runs.
Schedule::command('ops:prune-retention')
    ->dailyAt('03:20')
    ->onOneServer()
    ->withoutOverlapping(120);

// Paid extra WhatsApp numbers: pause those whose one-month term ended, and the
// included number while its plan is not active. Pausing never removes a number.
Schedule::command('whatsapp:enforce-terms')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping(30);

// Paid module add-ons (for example Custom Contact Groups): switch off a module when its term ends.
Schedule::command('modules:enforce-addons')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping(30);

// Plan expiry reminders: once a day, one server only. Each reminder is recorded, so a rerun never resends it.
Schedule::command('subscriptions:send-expiry-reminders')
    ->dailyAt('09:00')
    ->onOneServer()
    ->withoutOverlapping();

// Send Notification batches (Excel/CSV): every minute, one server only, never overlapping.
Schedule::command('batches:dispatch-due')
    ->everyMinute()
    ->runInBackground()
    ->onOneServer()
    ->withoutOverlapping();

// Scheduled messages: send each message at its time. Every minute, one server only, never overlapping.
Schedule::command('messages:dispatch-scheduled')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

// Signup email checks -- refresh the community list of temporary-mail domains once a week
// (App\Rules\DeliverableEmail). A failed download keeps the current list.
Schedule::command('security:refresh-disposable-domains')
    ->weekly()
    ->onOneServer()
    ->withoutOverlapping(30);

// CRM Sales Phase 5 — payment reminders: plan the due ones and send them, every hour, one server only.
// Each reminder occurrence is unique per invoice and rule, so a rerun never sends it twice.
Schedule::command('crm:send-payment-reminders')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping(30);

// CRM Sales Phase 2 — quotations / proposals past their validity become expired, once a day.
Schedule::command('crm:expire-quotations')
    ->dailyAt('00:30')
    ->onOneServer()
    ->withoutOverlapping();

// QA fixes (2026-10-14) — C14: the queue drains above and batches:dispatch-due run in the
// background (runInBackground), so a slow drain no longer delays scheduled messages and the
// heartbeat of the same tick.

// QA fixes (2026-10-14) — C15: the `default` queue (payment alerts, CSV alerts, contact-group
// sends, native group creation, developer webhooks) is drained too. Without a persistent
// worker those jobs used to sit in `queued` forever. Skipped under `sync` (jobs ran inline).
Schedule::command('queue:work '.config('queue.default').' --queue=default --stop-when-empty --max-time=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping()
    ->when(fn (): bool => config('queue.default') !== 'sync');

// QA fixes (2026-10-14) — CRM task / follow-up reminders to the assignee (once per due time).
Schedule::command('crm:send-task-reminders')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);

// QA fixes (2026-10-14) — Meta lead-ad leads that could not be read when they arrived.
Schedule::command('leads:retry-pending')
    ->everyTenMinutes()
    ->onOneServer()
    ->withoutOverlapping(30);

// QA fixes (2026-10-14) — Meta's verdict on submitted WhatsApp templates (fallback for the webhook).
Schedule::command('templates:sync-meta')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(30);

// 2026-10-19 — Education: WhatsApp fee reminders to parents (accounts that switched them on), 10 AM IST.
Schedule::command('education:fee-reminders')
    ->dailyAt('04:30')
    ->onOneServer()
    ->withoutOverlapping(60);

// 2026-10-19 — Education: weekly / monthly / quarterly attendance + test reports to parents, 9 AM IST.
Schedule::command('education:attendance-reports')
    ->dailyAt('03:30')
    ->onOneServer()
    ->withoutOverlapping(60);

// 2026-12-02 — Education: the next monthly / quarterly / yearly fee, a week before it is due (7:30 AM IST),
// before the fee reminders run.
Schedule::command('education:recurring-fees')
    ->dailyAt('02:00')
    ->onOneServer()
    ->withoutOverlapping(60);

// 2026-12-02 — Education: "test coming up" WhatsApp to parents, 9:30 AM IST.
Schedule::command('education:exam-reminders')
    ->dailyAt('04:00')
    ->onOneServer()
    ->withoutOverlapping(60);
