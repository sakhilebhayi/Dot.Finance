<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A business may let its ordinary members ask for things to be bought. Off until its owner or a finance manager says so. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_settings', fn (Blueprint $t) => $t->boolean('members_may_request')->default(false));
    }

    public function down(): void
    {
        Schema::table('purchase_settings', fn (Blueprint $t) => $t->dropColumn('members_may_request'));
    }
};
