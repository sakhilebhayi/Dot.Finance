<?php

use App\Support\Database\TableChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase requests and orders (docs/PURCHASE_ORDERS.md). One record with one life: someone asks, the business approves, and the approved
 * request becomes a numbered order to one supplier. Nothing here touches the ledger: only a supplier's bill does.
 */
return new class extends Migration
{
    private const SUBJECTS = ['expense', 'bill', 'payment', 'journal', 'invoice', 'period_close', 'budget'];

    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->string('title', 120);
            $table->text('reason');
            $table->date('needed_by')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('party_id')->nullable()->constrained('parties');
            $table->char('currency', 3);
            $table->unsignedBigInteger('fx_rate_e8')->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->bigInteger('total_cents')->default(0);
            $table->bigInteger('base_total_cents')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->text('rejection_reason')->nullable();

            // The order. Everything below is empty until an approved request is ordered, and fixed from then on.
            $table->string('number', 60)->nullable();
            $table->date('ordered_on')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('expected_on')->nullable();
            $table->text('delivery_address')->nullable();
            $table->text('supplier_note')->nullable();
            $table->json('buyer_snapshot')->nullable();
            $table->json('supplier_snapshot')->nullable();

            // The email that carries the PDF. The state is what is known: asked for, handed to the mail system, or failed.
            $table->string('sent_to')->nullable();
            $table->timestamp('send_requested_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('send_error')->nullable();

            $table->string('ended_reason')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('client_token', 60)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['user_id', 'number'], 'purchase_orders_user_number_unique');
            $table->unique(['team_id', 'number'], 'purchase_orders_team_number_unique');
            $table->unique(['user_id', 'client_token'], 'purchase_orders_user_token_unique');
            $table->unique(['team_id', 'client_token'], 'purchase_orders_team_token_unique');
            $table->index(['team_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index('party_id');
        });

        TableChecks::ownerRule('purchase_orders');
        TableChecks::add('purchase_orders', 'status_values', "status IN ('draft', 'awaiting_approval', 'approved', 'ordered', 'closed', 'cancelled')", ['status'], 'purchase_orders: unknown status');
        TableChecks::add('purchase_orders', 'totals_not_negative', 'total_cents >= 0 AND base_total_cents >= 0', ['total_cents', 'base_total_cents'], 'purchase_orders: totals cannot be negative');
        TableChecks::add('purchase_orders', 'order_is_complete', "status NOT IN ('ordered', 'closed') OR (number IS NOT NULL AND party_id IS NOT NULL)", ['status', 'number', 'party_id'], 'purchase_orders: an order has a number and a supplier');

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $this->owner($table);
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->string('description', 255);
            $table->unsignedBigInteger('quantity_e4');
            $table->bigInteger('unit_price_cents');
            $table->bigInteger('amount_cents');
            $table->timestamps();

            $table->unique(['purchase_order_id', 'line_no']);
        });

        TableChecks::ownerRule('purchase_order_lines');
        TableChecks::add('purchase_order_lines', 'amounts_sane', 'quantity_e4 > 0 AND unit_price_cents >= 0 AND amount_cents >= 0', ['quantity_e4', 'unit_price_cents', 'amount_cents'], 'purchase_order_lines: a quantity is above zero and an amount is never negative');

        $this->subjects([...self::SUBJECTS, 'purchase']);
    }

    public function down(): void
    {
        $this->subjects(self::SUBJECTS);

        foreach (['purchase_order_lines' => ['owner_rule', 'amounts_sane'], 'purchase_orders' => ['owner_rule', 'status_values', 'totals_not_negative', 'order_is_complete']] as $table => $names) {
            foreach ($names as $name) {
                TableChecks::drop($table, $name);
            }
            Schema::dropIfExists($table);
        }
    }

    /** The kinds of thing an approval policy and an approval request may be about. @param list<string> $kinds */
    private function subjects(array $kinds): void
    {
        $list = "'".implode("', '", $kinds)."'";

        foreach (['approval_policies' => 'subject_type', 'approval_requests' => 'subject_kind'] as $table => $column) {
            TableChecks::drop($table, 'subject_valid');
            TableChecks::add($table, 'subject_valid', "{$column} IN ({$list})", [$column], "{$table}: subject_valid");
        }
    }

    private function owner(Blueprint $table): void
    {
        $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
        $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
    }
};
