<?php

use App\Services\Mail\SystemEmailCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer support (owner request 2026-10-18): complaints raised from the website chatbot or the
 * dashboard, a Super Admin queue, and a public status page by complaint ID. A ticket has a
 * conversation of replies (customer <-> support). The support emails are added to the master
 * email templates when missing, exactly like 2026_10_16_100700 (an edited template is never
 * overwritten; SystemMailer falls back to the catalog either way).
 */
return new class extends Migration
{
    private const EMAILS = ['support.ticket_received', 'support.ticket_admin', 'support.ticket_reply', 'support.ticket_customer_reply'];

    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            // The complaint ID the customer tracks with, e.g. WH-7K3M9Q.
            $table->string('code', 16)->unique();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 191);
            $table->string('email', 191);
            $table->string('phone', 32)->nullable();
            $table->string('category', 32);
            $table->string('subject', 191);
            $table->text('description');
            $table->string('status', 20)->default('open');
            // website_chat (the website chatbot) or dashboard.
            $table->string('source', 20);
            $table->timestamp('last_reply_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
            $table->index('email');
        });

        Schema::create('support_ticket_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            // customer or support
            $table->string('author_type', 16);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 191);
            $table->text('body');
            $table->timestamps();
        });

        if (Schema::hasColumn('notification_templates', 'slug')) {
            $now = now();
            $existing = DB::table('notification_templates')->whereIn('slug', self::EMAILS)->pluck('slug')->all();
            foreach (self::EMAILS as $slug) {
                $template = SystemEmailCatalog::get($slug);
                if ($template === null || in_array($slug, $existing, true)) {
                    continue;
                }
                DB::table('notification_templates')->insert([
                    'slug' => $slug,
                    'is_system' => true,
                    'is_active' => true,
                    'name' => $template['name'],
                    'type' => 'raw_html',
                    'category' => $template['category'],
                    'description' => $template['description'],
                    'subject' => $template['subject'],
                    'body' => $template['body'],
                    'variables' => json_encode(SystemEmailCatalog::variablesFor($slug)),
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notification_templates', 'slug')) {
            DB::table('notification_templates')->whereIn('slug', self::EMAILS)->delete();
        }
        Schema::dropIfExists('support_ticket_replies');
        Schema::dropIfExists('support_tickets');
    }
};
