<?php

use App\Support\Database\Uniques;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2b: the platforms that may call Billing API v1, their signing keys, and the stored answers that make every write
 * idempotent. A key's secret is needed to check an HMAC, so it is kept encrypted with the app key (not hashed) and shown once when
 * made. Uniqueness is held by unique keys, never by row locks (production may be SQLite). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_platforms', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('status', 16)->default('active'); // active | paused
            $table->string('api_version', 8)->default('v1');
            $table->string('webhook_url', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('billing_platform_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            $table->string('key_id', 40)->unique();
            $table->text('secret');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['billing_platform_id', 'revoked_at'], Uniques::shortName('billing_platform_credentials_revoked_index'));
        });

        Schema::create('billing_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            $table->string('idempotency_key', 120);
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();
            $table->unique(['billing_platform_id', 'idempotency_key'], Uniques::shortName('billing_idempotency_keys_one_per_platform'));
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_idempotency_keys');
        Schema::dropIfExists('billing_platform_credentials');
        Schema::dropIfExists('billing_platforms');
    }
};
