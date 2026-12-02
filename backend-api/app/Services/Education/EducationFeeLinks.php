<?php

namespace App\Services\Education;

use App\Models\Collections\CollectionChargeAssignment;
use App\Models\Collections\CollectionPayment;
use App\Services\Mail\SystemMailer;
use Illuminate\Support\Str;

/**
 * Links a parent can open without logging in (2026-12-02): one fee's page (amount due, pay by UPI,
 * receipts) and the PDF receipt of a payment. Both hang off the fee's random public_token, created the
 * first time a link is needed; whoever has the link sees only that one fee.
 */
class EducationFeeLinks
{
    public function __construct(private readonly SystemMailer $mailer)
    {
    }

    public function token(CollectionChargeAssignment $assignment): string
    {
        if ($assignment->public_token) {
            return $assignment->public_token;
        }
        // Only set it while still empty, so two jobs racing on one fee end with the same link.
        CollectionChargeAssignment::query()->whereKey($assignment->id)->whereNull('public_token')->update(['public_token' => Str::random(40)]);

        return $assignment->public_token = (string) CollectionChargeAssignment::query()->whereKey($assignment->id)->value('public_token');
    }

    /** The parents' fee page in the web app. */
    public function payUrl(CollectionChargeAssignment $assignment): string
    {
        return $this->mailer->url('/fee/'.$this->token($assignment));
    }

    /** The PDF receipt of one payment (served by the API). */
    public function receiptUrl(CollectionChargeAssignment $assignment, CollectionPayment $payment): string
    {
        return url('/api/public/fees/'.$this->token($assignment).'/receipts/'.$payment->id);
    }
}
