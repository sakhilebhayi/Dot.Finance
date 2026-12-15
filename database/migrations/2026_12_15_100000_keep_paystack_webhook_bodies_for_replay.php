<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2a: an event that arrives before the thing it is about (a refund before its payment, a cancellation before the
 * subscription is linked) now waits and is replayed instead of being lost as ignored. To replay it the body is kept, encrypted with
 * the app key, and cleared 30 days after the event is finished. occurred_at is Paystack's own time for the event, so a late notice
 * can be told from a current one. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paystack_webhook_events', function (Blueprint $table) {
            $table->text('body')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('paystack_webhook_events', function (Blueprint $table) {
            $table->dropIndex(['status', 'updated_at']);
            $table->dropColumn(['body', 'occurred_at']);
        });
    }
};
