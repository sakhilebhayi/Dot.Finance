<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R-76 gig escrow: money a buyer pays for an InfoDot gig is held in the platform's Paystack balance until InfoDot releases it to
 * the earner or refunds it. All amounts are integer cents. Nothing here holds a bank account number: a recipient keeps Paystack's
 * recipient code, the last four digits, the bank code and a keyed fingerprint (HMAC, for idempotency only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gig_escrow_charges', function (Blueprint $table) {
            $table->id();
            $table->uuid('gig_ref')->unique();
            $table->uuid('business_ref')->index();
            $table->unsignedBigInteger('price_cents');
            $table->unsignedBigInteger('fee_cents');
            $table->unsignedBigInteger('total_cents');
            $table->string('currency', 3);
            $table->string('description', 140)->nullable();
            $table->string('return_url', 500)->nullable();
            $table->string('paystack_reference', 100)->unique();
            $table->string('authorization_url', 500)->nullable();
            // pending (checkout open), paid (held), failed (Paystack said the payment failed), cancelled (InfoDot cancelled while unpaid)
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('paid_cents')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->boolean('needs_review')->default(false);
            $table->timestamps();
        });

        Schema::create('gig_escrow_recipients', function (Blueprint $table) {
            $table->id();
            $table->uuid('earner_ref')->index();
            $table->string('recipient_code', 100);
            $table->string('last4', 4);
            $table->string('bank_code', 40);
            $table->char('account_fingerprint', 64);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['earner_ref', 'account_fingerprint']);
        });

        Schema::create('gig_escrow_movements', function (Blueprint $table) {
            $table->id();
            // Null for a payout: a platform payout (partner commission) is not tied to a charge.
            $table->foreignId('gig_escrow_charge_id')->nullable()->constrained('gig_escrow_charges')->restrictOnDelete();
            $table->string('kind', 8); // release | refund | payout
            $table->string('idempotency_key', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->foreignId('gig_escrow_recipient_id')->nullable()->constrained('gig_escrow_recipients')->restrictOnDelete();
            // pending (reserved; sent or being sent), succeeded, failed (money not moved), reversed (a transfer Paystack took back)
            $table->string('status', 16)->default('pending');
            $table->string('reason', 40)->nullable(); // payouts only, e.g. partner_commission
            $table->string('description', 140)->nullable(); // payouts only
            $table->string('paystack_reference', 100)->nullable()->unique(); // our transfer reference (releases and payouts)
            $table->string('paystack_code', 100)->nullable()->index(); // transfer code or refund id
            $table->string('failure_reason', 200)->nullable();
            $table->boolean('needs_review')->default(false);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'idempotency_key']);
            $table->index(['gig_escrow_charge_id', 'status']);
        });

        Schema::create('gig_escrow_outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('dedupe_key', 190)->unique();
            $table->uuid('gig_ref')->nullable()->index(); // null for payout events
            $table->uuid('payout_ref')->nullable()->index();
            $table->string('type', 24);
            $table->text('payload');
            // pending (to send or retry), sent, rejected (InfoDot refused the content: a person must look), dead (gave up)
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 200)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gig_escrow_outbox');
        Schema::dropIfExists('gig_escrow_movements');
        Schema::dropIfExists('gig_escrow_recipients');
        Schema::dropIfExists('gig_escrow_charges');
    }
};
