<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial readiness C8: InfoDot's paid platform plans use the same checkout, webhook, invoices and refunds as user licences.
 *
 * - licence_batches.product: "licences" (every existing row) or "platform_plan", with the platform and plan it is for.
 * - paystack_plans.product: a platform plan gets its own Paystack plan, never shared with a licence plan of the same amount, so a renewal
 *   matched by customer and plan can never be tied to the wrong kind of purchase. Existing plans are licence plans.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('licence_batches', function (Blueprint $table) {
            if (! Schema::hasColumn('licence_batches', 'product')) {
                $table->string('product', 20)->default('licences');
                $table->string('platform_key', 40)->nullable();
                $table->string('plan_slug', 60)->nullable();
            }
        });

        if (! Schema::hasColumn('paystack_plans', 'product')) {
            Schema::table('paystack_plans', function (Blueprint $table) {
                $table->string('product', 20)->default('licences');
            });
            Schema::table('paystack_plans', function (Blueprint $table) {
                $table->dropUnique(['amount_minor', 'currency', 'interval']);
                $table->unique(['amount_minor', 'currency', 'interval', 'product']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('paystack_plans', 'product')) {
            Schema::table('paystack_plans', function (Blueprint $table) {
                $table->dropUnique(['amount_minor', 'currency', 'interval', 'product']);
                $table->unique(['amount_minor', 'currency', 'interval']);
                $table->dropColumn('product');
            });
        }

        if (Schema::hasColumn('licence_batches', 'product')) {
            Schema::table('licence_batches', function (Blueprint $table) {
                $table->dropColumn(['product', 'platform_key', 'plan_slug']);
            });
        }
    }
};
