<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where sign-ups, logins, task submissions and withdrawal requests
        // came from. Device ids are stored only as keyed hashes. Rows are
        // deleted after risk.retention_days by risk:prune-signals.
        Schema::create('risk_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->string('ip_address', 45)->nullable();
            $table->char('ip_country', 2)->nullable();
            $table->char('device_hash', 64)->nullable();
            $table->char('fingerprint_hash', 64)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('proxy_reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index(['device_hash', 'created_at']);
            $table->index(['ip_address', 'created_at']);
            $table->index(['fingerprint_hash', 'ip_address']);
            $table->index('created_at');
        });

        // Things staff should look at. open_key is "user:kind" while the
        // flag is open and null afterwards: at most one open flag per kind.
        Schema::create('risk_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->string('status', 20)->default('open');
            $table->string('summary', 255);
            $table->json('details')->nullable();
            $table->boolean('holds_withdrawals')->default(false);
            $table->string('open_key', 80)->nullable()->unique();
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'detected_at']);
            $table->index(['user_id', 'kind', 'status']);
        });

        // Optional local IP-to-country table for RISK_GEOIP_DRIVER=database,
        // filled by risk:import-ip-countries. Addresses are 16-byte keys
        // (IPv4 as ::ffff:a.b.c.d) so one index covers both families.
        Schema::create('ip_country_ranges', function (Blueprint $table) {
            $table->id();
            $table->binary('range_start', 16);
            $table->binary('range_end', 16);
            $table->char('country_code', 2);

            $table->index('range_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_country_ranges');
        Schema::dropIfExists('risk_flags');
        Schema::dropIfExists('risk_signals');
    }
};
