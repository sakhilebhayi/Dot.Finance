<?php

use App\Support\Database\TableChecks;
use App\Support\Database\Uniques;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What arrived against a purchase order, and which order a supplier's bill is for (docs/PURCHASE_ORDERS.md). A receipt is never edited or
 * deleted: a wrong one is undone, with a reason, and stays on record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->date('received_on');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('undone_reason')->nullable();
            $table->string('client_token', 60)->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'client_token']);
        });
        TableChecks::ownerRule('purchase_receipts');

        Schema::create('purchase_receipt_lines', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained('purchase_receipts')->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            $table->unsignedBigInteger('quantity_e4');
            $table->timestamps();

            $table->unique(['purchase_receipt_id', 'purchase_order_line_id'], Uniques::shortName('purchase_receipt_lines_one_per_order_line'));
        });
        TableChecks::ownerRule('purchase_receipt_lines');
        TableChecks::add('purchase_receipt_lines', 'quantity_positive', 'quantity_e4 > 0', ['quantity_e4'], 'purchase_receipt_lines: a quantity is above zero');

        // SQLite cannot add a foreign key without rebuilding the table, which would drop its checks: the column alone is added there.
        foreach (['bills' => ['purchase_order_id', 'purchase_orders'], 'bill_lines' => ['purchase_order_line_id', 'purchase_order_lines']] as $table => [$column, $parent]) {
            Schema::table($table, function (Blueprint $t) use ($column, $parent) {
                DB::getDriverName() === 'sqlite'
                    ? $t->unsignedBigInteger($column)->nullable()->index()
                    : $t->foreignId($column)->nullable()->index()->constrained($parent)->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['bill_lines' => 'purchase_order_line_id', 'bills' => 'purchase_order_id'] as $table => $column) {
            Schema::table($table, function (Blueprint $t) use ($column) {
                if (DB::getDriverName() !== 'sqlite') {
                    $t->dropForeign([$column]);
                }
                $t->dropIndex([$column]);
            });
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
        }

        TableChecks::drop('purchase_receipt_lines', 'quantity_positive');
        foreach (['purchase_receipt_lines', 'purchase_receipts'] as $table) {
            TableChecks::drop($table, 'owner_rule');
            Schema::dropIfExists($table);
        }
    }

    private function owner(Blueprint $table): void
    {
        $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
        $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
    }
};
