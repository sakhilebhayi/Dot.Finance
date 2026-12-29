<?php

use App\Support\Database\Guards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2g. billing_audit: every admin and system action on billing records, hash chained like the journals (each row
 * carries the hash of the one before), append-only in the database on both engines. billing_refunds: refund requests and their
 * approval by a Finance person with billing.refund; the money changes only when Paystack confirms. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_audit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sequence')->unique();
            $table->string('action', 60);
            $table->string('subject_type', 40);
            $table->string('subject_id', 64);
            $table->string('actor', 120);
            $table->text('details'); // the canonical JSON text the hash was made from, stored as text so no engine reorders it
            $table->string('recorded_at', 20); // UTC, to the second, as hashed
            $table->char('prev_hash', 64)->nullable();
            $table->char('entry_hash', 64)->unique();
            $table->unsignedSmallInteger('hash_version')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('billing_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('billing_payment_id')->constrained('billing_payments')->restrictOnDelete();
            $table->foreignId('billing_platform_id')->nullable()->constrained('billing_platforms')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('reason', 255);
            $table->string('status', 20)->default('requested'); // requested, approved (sent to Paystack), processed, rejected
            $table->string('requested_by', 120);
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->string('paystack_refund_id', 64)->nullable()->unique();
            $table->string('last_error', 200)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        $msg = 'billing audit rows are append-only';
        if (Guards::inTriggers()) {
            Guards::install("CREATE TRIGGER IF NOT EXISTS billing_audit_no_update BEFORE UPDATE ON billing_audit BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            Guards::install("CREATE TRIGGER IF NOT EXISTS billing_audit_no_delete BEFORE DELETE ON billing_audit BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
        } elseif (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION billing_audit_immutable() RETURNS trigger AS \$\$
BEGIN
    RAISE EXCEPTION '{$msg}: % is not allowed', TG_OP;
END;
\$\$ LANGUAGE plpgsql
SQL);
            DB::unprepared('CREATE TRIGGER billing_audit_immutable BEFORE UPDATE OR DELETE ON billing_audit FOR EACH ROW EXECUTE FUNCTION billing_audit_immutable()');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS billing_audit_immutable ON billing_audit');
            DB::unprepared('DROP FUNCTION IF EXISTS billing_audit_immutable()');
        }
        Schema::dropIfExists('billing_refunds');
        Schema::dropIfExists('billing_audit');
    }
};
