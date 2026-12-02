<?php

namespace App\Jobs;

use App\Services\WhatsApp\DirectMessageDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends one new-lead WhatsApp alert to the business (owner request 2026-12-02).
 * Built and dispatched by CrmLeadRouter::sendWhatsAppAlert().
 *
 * One attempt only: a WhatsApp send is not idempotent, and a missed alert is better than
 * the same lead twice on someone's phone. The result is in message_dispatch_logs
 * (source crm_lead_alert).
 */
class SendLeadWhatsAppAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const DISPATCH_SOURCE = 'crm_lead_alert';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $accountId,
        public readonly int $crmLeadId,
        public readonly string $phone,
        public readonly string $message,
    ) {}

    public function handle(): void
    {
        $result = DirectMessageDispatcher::dispatch($this->accountId, $this->phone, 'text', ['body' => $this->message], source: self::DISPATCH_SOURCE);

        if (($result['status'] ?? null) !== 'sent') {
            Log::info('New-lead WhatsApp alert not sent.', [
                'account_id' => $this->accountId, 'crm_lead_id' => $this->crmLeadId,
                'status' => $result['status'] ?? null, 'message' => $result['message'] ?? null,
            ]);
        }
    }
}
