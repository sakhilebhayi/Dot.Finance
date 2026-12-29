<?php

use App\Support\Database\Uniques;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Central billing 2d: the billed party is a business (one account per InfoDot company), never a user. A platform may act only on an
 * account it is linked to. Who may see and pay an account's bills is the company's owner and InfoDot admins, plus anyone added here
 * by name. Deleting anything in a platform never deletes an account: the keys restrict. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('infodot_company_uuid', 36)->unique();
            $table->string('name', 120);
            $table->text('billing_email')->nullable();
            $table->string('vat_number', 10)->nullable();
            $table->string('paystack_customer_code', 60)->nullable();
            $table->string('status', 12)->default('active'); // active | closed
            $table->timestamps();
        });

        Schema::create('billing_account_platforms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->restrictOnDelete();
            $table->foreignId('billing_platform_id')->constrained('billing_platforms')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['billing_account_id', 'billing_platform_id'], Uniques::shortName('billing_account_platforms_one_each'));
        });

        Schema::create('billing_account_admins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_account_id')->constrained('billing_accounts')->restrictOnDelete();
            $table->string('infodot_user_uuid', 64);
            $table->string('role', 16); // owner | billing_admin | viewer
            $table->string('added_by', 120);
            $table->timestamps();
            $table->unique(['billing_account_id', 'infodot_user_uuid'], Uniques::shortName('billing_account_admins_one_each'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_account_admins');
        Schema::dropIfExists('billing_account_platforms');
        Schema::dropIfExists('billing_accounts');
    }
};
