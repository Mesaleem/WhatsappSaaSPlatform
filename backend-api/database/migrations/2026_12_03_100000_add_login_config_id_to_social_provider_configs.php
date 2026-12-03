<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook Login for Business configuration ID (2026-12-03). A Business-type Meta app asks for its
 * permissions through a configuration (Facebook Login for Business -> Configurations), sent as
 * `config_id` on the login dialog. The old `scope=` list only works for people with a role on the app,
 * so every other client saw "Feature unavailable". Null = keep sending `scope` as before.
 * Not a secret: the ID is visible in the login URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_provider_configs', function (Blueprint $table) {
            $table->string('login_config_id', 40)->nullable()->after('scope_groups');
        });
    }

    public function down(): void
    {
        Schema::table('social_provider_configs', function (Blueprint $table) {
            $table->dropColumn('login_config_id');
        });
    }
};
