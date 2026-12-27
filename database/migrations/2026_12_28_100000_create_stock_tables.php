<?php

use App\Support\Database\TableChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock (docs/STOCK.md): the things a business keeps count of, and every time that count changed. A count is the sum of its movements and is
 * never typed over; a movement is never edited or deleted. Quantities only: nothing here touches the ledger.
 *
 * An order line may say what becomes of the goods: counted as stock (and as which item), or equipment the business keeps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_items', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->string('unit', 20);
            $table->unsignedBigInteger('low_at_e4')->nullable();
            $table->string('kept_at', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('client_token', 60)->nullable();
            $table->timestamps();

            foreach (['name', 'code', 'client_token'] as $column) {
                $table->unique(['user_id', $column], "stock_items_user_{$column}_unique");
                $table->unique(['team_id', $column], "stock_items_team_{$column}_unique");
            }
        });
        TableChecks::ownerRule('stock_items');

        Schema::create('stock_movements', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->string('kind', 20);
            $table->bigInteger('quantity_e4');
            $table->date('happened_on');
            $table->foreignId('purchase_receipt_line_id')->nullable()->constrained('purchase_receipt_lines')->restrictOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('client_token', 60)->nullable();
            $table->timestamps();

            $table->unique(['purchase_receipt_line_id', 'kind']);
            $table->unique(['stock_item_id', 'client_token']);
            $table->index(['stock_item_id', 'happened_on']);
        });
        TableChecks::ownerRule('stock_movements');
        TableChecks::add('stock_movements', 'direction', "(kind IN ('opening', 'delivery', 'bought', 'returned') AND quantity_e4 > 0) OR (kind IN ('delivery_undone', 'used', 'sold', 'damaged', 'lost') AND quantity_e4 < 0) OR kind = 'count'", ['kind', 'quantity_e4'], 'stock_movements: unknown kind, or a quantity in the wrong direction');

        // SQLite cannot add a foreign key without rebuilding the table, which would drop its checks: the column alone is added there.
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->string('goes_to', 20)->nullable();
            DB::getDriverName() === 'sqlite'
                ? $table->unsignedBigInteger('stock_item_id')->nullable()->index()
                : $table->foreignId('stock_item_id')->nullable()->index()->constrained('stock_items')->restrictOnDelete();
        });
        TableChecks::add('purchase_order_lines', 'goes_to_valid', "(goes_to IS NULL AND stock_item_id IS NULL) OR (goes_to IS NOT NULL AND ((goes_to = 'stock' AND stock_item_id IS NOT NULL) OR (goes_to = 'equipment' AND stock_item_id IS NULL)))", ['goes_to', 'stock_item_id'], 'purchase_order_lines: goods go to one stock item, or are equipment, or neither');
    }

    public function down(): void
    {
        TableChecks::drop('purchase_order_lines', 'goes_to_valid');
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['stock_item_id']);
            }
            $table->dropIndex(['stock_item_id']);
        });
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->dropColumn(['stock_item_id', 'goes_to']));

        TableChecks::drop('stock_movements', 'direction');
        foreach (['stock_movements', 'stock_items'] as $table) {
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
