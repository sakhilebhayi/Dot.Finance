<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (M-07): every refund id applied to a payment is remembered, not only the latest, so a redelivered earlier
 * partial refund is recognised. Existing payments are seeded with the one id they hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('licence_payments', 'refund_ids')) {
            Schema::table('licence_payments', fn (Blueprint $t) => $t->json('refund_ids')->nullable());
        }

        DB::table('licence_payments')->whereNotNull('refund_id')->whereNull('refund_ids')->orderBy('id')->each(function ($row) {
            DB::table('licence_payments')->where('id', $row->id)->update(['refund_ids' => json_encode([$row->refund_id])]);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('licence_payments', 'refund_ids')) {
            Schema::table('licence_payments', fn (Blueprint $t) => $t->dropColumn('refund_ids'));
        }
    }
};
