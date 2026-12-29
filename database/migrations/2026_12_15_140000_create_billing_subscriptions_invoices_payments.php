<?php

use App\Support\Database\Uniques;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2e: one model for every platform's sales. A subscription belongs to a business account and a platform and has lines
 * (product, quantity, the price version charged), so InfoDot seats and Mines machine allocations are the same thing. An invoice keeps a
 * copy of its lines and is never edited once paid. A payment is unique by Paystack reference and is only ever written by Finance after
 * Paystack's own verify call. billing_events_out records what platforms must be told. Keys restrict deletes. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->restrictOnDelete();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            // pending, active, past_due, cancelled (paid to the period end), ended, abandoned (checkout never started)
            $table->string('status', 16)->default('pending')->index();
            $table->string('interval', 8); // month | year
            $table->unsignedBigInteger('total_cents');
            $table->string('currency', 3)->default('ZAR');
            $table->text('customer_email')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->string('paystack_reference', 120)->nullable()->unique();
            $table->string('paystack_plan_code', 60)->nullable()->index();
            $table->string('paystack_customer_code', 60)->nullable()->index();
            $table->string('paystack_subscription_code', 60)->nullable()->unique();
            $table->text('paystack_email_token')->nullable();
            $table->text('checkout_url')->nullable();
            $table->string('return_url', 255)->nullable();
            $table->boolean('needs_review')->default(false);
            $table->string('migrated_from', 60)->nullable();
            $table->timestamps();
            $table->index(['billing_account_id', 'billing_platform_id'], Uniques::shortName('billing_subscriptions_account_platform_index'));
        });

        Schema::create('billing_subscription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_subscription_id')->constrained('billing_subscriptions')->restrictOnDelete();
            $table->foreignId('billing_product_id')->constrained('billing_products')->restrictOnDelete();
            $table->foreignId('billing_price_id')->constrained('billing_prices')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_cents');
            $table->unsignedBigInteger('line_cents');
            $table->timestamps();
            $table->unique(['billing_subscription_id', 'billing_product_id'], Uniques::shortName('billing_subscription_items_one_per_product'));
        });

        Schema::create('billing_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('number', 20)->nullable()->unique();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->restrictOnDelete();
            $table->foreignId('billing_subscription_id')->constrained('billing_subscriptions')->restrictOnDelete();
            $table->string('status', 8)->default('open'); // open | paid | void
            $table->json('lines');
            $table->unsignedBigInteger('subtotal_cents');
            $table->unsignedBigInteger('vat_cents');
            $table->unsignedBigInteger('total_cents');
            $table->string('currency', 3)->default('ZAR');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('billing_payments', function (Blueprint $table) {
            $table->id();
            $table->string('paystack_reference', 120)->unique();
            $table->foreignId('billing_subscription_id')->nullable()->constrained('billing_subscriptions')->restrictOnDelete();
            $table->foreignId('billing_invoice_id')->nullable()->constrained('billing_invoices')->restrictOnDelete();
            $table->string('kind', 12); // initial | renewal
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3);
            // paid, refunded, partially_refunded, unmatched (money no subscription could be tied to: a person must look)
            $table->string('status', 20);
            $table->unsignedBigInteger('refunded_cents')->default(0);
            $table->json('refund_ids')->nullable();
            $table->timestamp('paid_at');
            $table->timestamp('verified_at');
            $table->timestamps();
        });

        // Events to platforms (delivered in 2f). sequence runs per account and platform, so a platform can drop a stale event.
        Schema::create('billing_events_out', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('type', 40);
            $table->json('payload');
            $table->string('status', 10)->default('pending'); // pending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('last_error', 200)->nullable();
            $table->timestamps();
            $table->unique(['billing_account_id', 'billing_platform_id', 'sequence'], Uniques::shortName('billing_events_out_sequence_unique'));
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events_out');
        Schema::dropIfExists('billing_payments');
        Schema::dropIfExists('billing_invoices');
        Schema::dropIfExists('billing_subscription_items');
        Schema::dropIfExists('billing_subscriptions');
    }
};
