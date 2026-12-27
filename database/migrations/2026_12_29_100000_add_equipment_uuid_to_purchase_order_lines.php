<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The reference Dot.Assets keeps for equipment that came on an order (docs/STOCK.md). It is given when a line is marked as equipment and never
 * changes after that, so the same goods are always the same reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->uuid('equipment_uuid')->nullable()->unique());

        DB::table('purchase_order_lines')->where('goes_to', 'equipment')->orderBy('id')->select('id')
            ->each(fn (object $line) => DB::table('purchase_order_lines')->where('id', $line->id)->update(['equipment_uuid' => (string) Str::uuid()]));
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->dropUnique(['equipment_uuid']));
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->dropColumn('equipment_uuid'));
    }
};
