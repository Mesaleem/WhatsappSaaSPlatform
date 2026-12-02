<?php

namespace App\Services\Education;

use App\Models\Account;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionPayment;
use App\Models\Education\EducationSetting;
use App\Models\Education\EducationStudent;
use App\Services\Collections\BillingCollectionService;
use App\Services\Pdf\SimplePdfWriter;

/**
 * A fee receipt as a PDF (2026-12-02), laid out by the existing SimplePdfWriter::renderInvoice() —
 * no new dependency. Rendered on demand from the payment and its fee, never stored. Amounts are
 * written "INR" (the built-in font has no rupee sign).
 */
class EducationFeeReceiptPdf
{
    public function __construct(private readonly BillingCollectionService $core)
    {
    }

    public function render(Account $account, CollectionChargeAssignment $assignment, CollectionPayment $payment): string
    {
        return SimplePdfWriter::renderInvoice($this->layout($account, $assignment, $payment));
    }

    public function filename(CollectionPayment $payment): string
    {
        return 'fee-receipt-'.$payment->id.'.pdf';
    }

    /** @return array<string, mixed> */
    public function layout(Account $account, CollectionChargeAssignment $assignment, CollectionPayment $payment): array
    {
        $assignment->loadMissing(['item', 'contact']);
        $row = $this->core->present($account, $assignment);
        $student = EducationStudent::query()->where('account_id', $account->id)->where('contact_id', $assignment->contact_id)->first();
        $settings = EducationSetting::for((int) $account->id);
        $money = static fn ($v): string => 'INR '.number_format((float) $v, 2);
        $paid = (float) $payment->amount;
        $settled = (float) $row['outstanding'] <= 0;

        return [
            'company' => (string) ($account->company_name ?: 'Institute'),
            'subtitle' => (string) ($account->primary_phone ?? ''),
            'accent' => '#0F766E',
            'title' => 'FEE RECEIPT',
            'number' => 'R-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
            'issued_on' => $payment->payment_date->format('d M Y'),
            'status' => $settled ? 'PAID' : 'PART PAID',
            'status_color' => $settled ? '#059669' : '#D97706',
            'billed_to' => array_values(array_filter([
                (string) $assignment->contact?->name,
                $student?->admission_number ? 'Admission no. '.$student->admission_number : null,
            ])),
            'details' => array_values(array_filter([
                ['Payment date', $payment->payment_date->format('d M Y')],
                $payment->payment_method ? ['Paid by', ucfirst(str_replace('_', ' ', (string) $payment->payment_method))] : null,
                $payment->reference ? ['Reference', (string) $payment->reference] : null,
                $assignment->due_date ? ['Fee due date', $assignment->due_date->format('d M Y')] : null,
            ])),
            'items' => [[(string) ($row['charge_name'] ?? 'Fee'), '1', $money($paid), $money($paid)]],
            'subtotal' => $money($paid),
            'tax' => $money(0),
            'tax_note' => null,
            'total' => $money($paid),
            'payment' => [
                ['Fee amount', $money($row['amount_due'])],
                ['Paid so far', $money($row['amount_paid'])],
                ['Balance', $money($row['outstanding'])],
            ],
            'footer' => array_values(array_filter([
                $settings->receipt_note ? str_replace("\n", ' ', (string) $settings->receipt_note) : null,
                'This is a computer-generated receipt.',
            ])),
        ];
    }
}
