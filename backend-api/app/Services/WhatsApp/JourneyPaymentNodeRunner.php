<?php

namespace App\Services\WhatsApp;

use App\Models\Account;
use App\Models\Contact;
use App\Models\CrmDocument;
use App\Models\CrmGatewaySetting;
use App\Models\WhatsAppFlowSession;
use App\Services\Crm\Sales\CrmDeliveryService;
use App\Services\Crm\Sales\CrmDocumentService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Runs a journey's Payment node (2026-10-19): the customer gets a pay link for the amount.
 *
 * The money goes to the BUSINESS, through its own payment gateway (CRM → Sales settings → Online
 * payments; Razorpay / Stripe keys of the business, never WapHub's). The node creates and issues a
 * CRM invoice for the customer (found or added as a contact by phone) with one line -- the node's
 * description and amount -- and the journey then sends the invoice's public pay page link
 * (/d/{token}). The payment itself is recorded by the existing, verified CRM checkout / webhook,
 * exactly as for any invoice; the invoice shows in CRM → Sales.
 *
 * Idempotent per visit: the created invoice id is written into the session (through $persist)
 * before anything is sent, so a retry re-sends the same link instead of issuing a second invoice.
 *
 * Variables afterwards: payment_link, payment_invoice_number, payment_amount.
 */
class JourneyPaymentNodeRunner
{
    /** context key => [node key => invoice id] for invoices created by this session. */
    public const STATE_KEY = '@payments';

    public function __construct(
        private readonly CrmDocumentService $documents,
        private readonly CrmDeliveryService $delivery,
    ) {
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  Closure(array<string, mixed>): bool  $persist  writes the session context (guarded)
     * @return array{context: array<string, mixed>, message: string, invoice_id: int}
     *
     * @throws JourneyStepFailed
     */
    public function prepare(Account $account, WhatsAppFlowSession $session, array $node, Closure $persist): array
    {
        $nodeId = (string) ($node['id'] ?? '');
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $context = is_array($session->context_data) ? $session->context_data : [];
        $nodeKey = JourneyAiNodeRunner::nodeKey($nodeId);

        $settings = CrmGatewaySetting::query()->forAccount((int) $account->id)->first();
        if (! $settings || ! $settings->isUsable()) {
            throw new JourneyStepFailed("Node '{$nodeId}' (payment): online payments are not set up for this business yet (CRM → Sales settings → Online payments).", 'invalid_configuration', false);
        }

        $amount = number_format((float) ($data['amount'] ?? 0), 2, '.', '');
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'INR'))) ?: 'INR';
        $varSystem = JourneyActionConfig::systemVariables($session->phone_number, (int) $session->account_id, (int) $session->flow_id, (int) $session->id);
        $description = trim(JourneyActionConfig::renderText((string) ($data['description'] ?? ''), $context, $varSystem)) ?: 'Payment';

        $invoice = null;
        $existingId = $context[self::STATE_KEY][$nodeKey] ?? null;
        if (is_int($existingId)) {
            $invoice = CrmDocument::query()->where('account_id', $account->id)->find($existingId);
        }

        if (! $invoice) {
            try {
                $contact = $this->contactFor($account, (string) $session->phone_number, $context);
                $invoice = $this->documents->create($account, CrmDocument::TYPE_INVOICE, [
                    'title' => mb_substr($description, 0, 190),
                    'contact_id' => $contact->id,
                    'notes' => 'Created by a WhatsApp journey.',
                    'items' => [['description' => mb_substr($description, 0, 190), 'quantity' => '1', 'unit_price' => $amount, 'tax_rate' => '0']],
                ], null);
                $invoice->forceFill(['currency' => $currency])->save();
                $invoice = $this->documents->issue($invoice, null);
            } catch (ValidationException $e) {
                throw new JourneyStepFailed("Node '{$nodeId}' (payment): the invoice could not be created — ".collect($e->errors())->flatten()->first(), 'invalid_configuration', false);
            }

            $context[self::STATE_KEY] = (is_array($context[self::STATE_KEY] ?? null) ? $context[self::STATE_KEY] : []) + [$nodeKey => (int) $invoice->id];
            $persist($context);
        }

        $link = $this->delivery->viewUrl($invoice);
        $context['payment_link'] = $link;
        $context['payment_invoice_number'] = (string) $invoice->number;
        $context['payment_amount'] = $currency.' '.$amount;

        return [
            'context' => $context,
            'message' => "{$description}\nAmount: {$currency} {$amount}\n\nPay securely here: {$link}",
            'invoice_id' => (int) $invoice->id,
        ];
    }

    /** After the link went out: forget the per-visit invoice, so the next visit of this node bills again. */
    public static function contextAfter(array $context, string $nodeId): array
    {
        unset($context[self::STATE_KEY][JourneyAiNodeRunner::nodeKey($nodeId)]);
        if (($context[self::STATE_KEY] ?? null) === []) {
            unset($context[self::STATE_KEY]);
        }

        return $context;
    }

    /** @param array<string, mixed> $context */
    private function contactFor(Account $account, string $phone, array $context): Contact
    {
        $name = null;
        foreach (['customer_name', 'name', 'full_name'] as $key) {
            if (is_string($context[$key] ?? null) && trim($context[$key]) !== '') {
                $name = mb_substr(trim($context[$key]), 0, 120);
                break;
            }
        }

        $existing = Contact::query()->where('account_id', $account->id)->where('phone_number', $phone)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return Contact::query()->create(['account_id' => $account->id, 'phone_number' => $phone, 'name' => $name ?? $phone]);
        } catch (QueryException) {
            return Contact::query()->where('account_id', $account->id)->where('phone_number', $phone)->firstOrFail();
        }
    }
}
