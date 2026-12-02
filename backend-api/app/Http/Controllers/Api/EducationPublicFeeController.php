<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionPayment;
use App\Models\Education\EducationSetting;
use App\Models\Education\EducationStudent;
use App\Services\Collections\BillingCollectionService;
use App\Services\Education\EducationFeeLinks;
use App\Services\Education\EducationFeeReceiptPdf;
use App\Services\Education\EducationFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The parents' fee page (2026-12-02), opened from the link in a fee reminder / receipt WhatsApp —
 * no login. The random token names exactly one fee; nothing else of the institute is reachable.
 *
 *   GET /api/public/fees/{token}                       the fee, its balance, UPI details, receipts
 *   GET /api/public/fees/{token}/receipts/{paymentId}  one payment's PDF receipt
 *
 * Paying is by UPI to the institute's own UPI ID; the institute records the payment as before
 * (Education → Fees), which sends the "fee paid" WhatsApp with the receipt link.
 */
class EducationPublicFeeController extends Controller
{
    public function __construct(
        private readonly BillingCollectionService $core,
        private readonly EducationFeeLinks $links,
        private readonly EducationFeeReceiptPdf $pdf,
    ) {
    }

    public function show(string $token): JsonResponse
    {
        [$account, $assignment] = $this->resolve($token);
        $row = $this->core->present($account, $assignment);
        $settings = EducationSetting::for((int) $account->id);
        $student = EducationStudent::query()->where('account_id', $account->id)->where('contact_id', $assignment->contact_id)->first();
        $outstanding = (float) $row['outstanding'];
        $cancelled = $assignment->cancelled_at !== null;

        $upi = null;
        if ($settings->upi_id && $outstanding > 0 && ! $cancelled) {
            $payee = $settings->upi_name ?: (string) $account->company_name;
            $note = mb_substr(trim(($row['charge_name'] ?? 'Fee').' '.($assignment->contact?->name ?? '')), 0, 60);
            $upi = [
                'id' => $settings->upi_id,
                'name' => $payee,
                'link' => 'upi://pay?'.http_build_query(['pa' => $settings->upi_id, 'pn' => $payee, 'am' => number_format($outstanding, 2, '.', ''), 'cu' => 'INR', 'tn' => $note], '', '&', PHP_QUERY_RFC3986),
            ];
        }

        $payments = CollectionPayment::query()->where('account_id', $account->id)->where('charge_assignment_id', $assignment->id)
            ->orderBy('payment_date')->orderBy('id')->get()
            ->map(fn (CollectionPayment $p) => [
                'id' => $p->id,
                'amount' => number_format((float) $p->amount, 2, '.', ''),
                'payment_date' => $p->payment_date->toDateString(),
                'payment_method' => $p->payment_method,
                'receipt_url' => $this->links->receiptUrl($assignment, $p),
            ])->all();

        return response()->json(['data' => [
            'institute' => (string) $account->company_name,
            'institute_phone' => $account->primary_phone,
            'student_name' => (string) $assignment->contact?->name,
            'admission_number' => $student?->admission_number,
            'fee_name' => (string) ($row['charge_name'] ?? 'Fee'),
            'due_date' => $assignment->due_date?->toDateString(),
            'amount_due' => $row['amount_due'],
            'amount_paid' => $row['amount_paid'],
            'outstanding' => $row['outstanding'],
            'status' => $cancelled ? 'cancelled' : $row['status'],
            'upi' => $upi,
            'payments' => $payments,
        ]]);
    }

    public function receipt(string $token, int $paymentId): Response
    {
        [$account, $assignment] = $this->resolve($token);
        $payment = CollectionPayment::query()->where('account_id', $account->id)->where('charge_assignment_id', $assignment->id)->find($paymentId);
        abort_unless($payment !== null, 404, 'Receipt not found.');

        return response($this->pdf->render($account, $assignment, $payment), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->pdf->filename($payment).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array{0: Account, 1: CollectionChargeAssignment} */
    private function resolve(string $token): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1, 404, 'This fee link is not valid.');
        $assignment = CollectionChargeAssignment::query()->where('public_token', $token)->with(['item', 'contact'])->first();
        abort_unless($assignment !== null && $assignment->item?->scope === EducationFeeService::SCOPE, 404, 'This fee link is not valid.');
        $account = Account::query()->find($assignment->account_id);
        abort_unless($account !== null && $account->status !== 'suspended', 404, 'This fee link is not valid.');

        return [$account, $assignment];
    }
}
