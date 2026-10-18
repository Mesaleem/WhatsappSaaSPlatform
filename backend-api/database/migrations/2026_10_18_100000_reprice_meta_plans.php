<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meta plans repriced (owner decision 2026-10-18): Meta Growth ₹4,999 → ₹1,999, Meta Pro
 * ₹7,999 → ₹2,999. The plan fee pays for features only; messages are paid per message from
 * the message wallet (first 1,000 service messages a month free), so the fee can be lower.
 * Meta's own cost per message (India, from 2026-10-01: marketing ₹0.8631, utility /
 * authentication ₹0.115) stays below the wallet rates. Orders already placed keep the price
 * captured on their invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')->where('slug', 'meta_growth')->update(['price' => 1999.00, 'updated_at' => now()]);
        DB::table('plans')->where('slug', 'meta_pro')->update(['price' => 2999.00, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('plans')->where('slug', 'meta_growth')->update(['price' => 4999.00, 'updated_at' => now()]);
        DB::table('plans')->where('slug', 'meta_pro')->update(['price' => 7999.00, 'updated_at' => now()]);
    }
};
