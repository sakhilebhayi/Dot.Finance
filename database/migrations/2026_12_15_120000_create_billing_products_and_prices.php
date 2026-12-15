<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2c: what platforms sell (products, defined by the platform) and what it costs (prices, owned by Finance). A price is
 * never edited: a change is a new version, proposed and then approved by a named person, and the version it replaces ends when the new
 * one starts. Money in cents. Nothing is seeded here: today's prices are entered as version 1 by the owner, unchanged. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            $table->string('code', 80)->unique();
            $table->string('name', 120);
            $table->string('kind', 16); // seat | allocation | plan | one_off
            $table->string('unit', 40);
            $table->string('status', 16)->default('pending'); // pending | approved | retired
            $table->timestamps();
        });

        Schema::create('billing_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_product_id')->constrained('billing_products')->restrictOnDelete();
            $table->string('interval', 8); // month | year | once
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3)->default('ZAR');
            $table->boolean('vat_inclusive');
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();
            $table->string('status', 12)->default('proposed'); // proposed | approved | rejected
            $table->string('proposed_by', 120);
            $table->string('approved_by', 120)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unique(['billing_product_id', 'interval', 'version']);
            $table->index(['billing_product_id', 'interval', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_prices');
        Schema::dropIfExists('billing_products');
    }
};
