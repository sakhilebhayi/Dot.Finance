<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3: InfoDot is the ceiling for who belongs to a company.
 *
 * - team_user.infodot_synced_at records the last time InfoDot itself confirmed the membership (set by the
 *   sign-in sync). A row that never got a stamp was made locally and is what `finance:teams:prune-unknown` removes.
 * - Open invitations on company teams were local grants that bypass InfoDot; they are withdrawn.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('team_user', 'infodot_synced_at')) {
            Schema::table('team_user', function (Blueprint $table) {
                $table->timestamp('infodot_synced_at')->nullable();
            });
        }

        if (Schema::hasTable('team_invitations')) {
            $companies = DB::table('teams')->where('personal_team', false)->whereNotNull('infodot_team_uuid')->pluck('id');
            DB::table('team_invitations')->whereIn('team_id', $companies)->delete();
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('team_user', 'infodot_synced_at')) {
            Schema::table('team_user', function (Blueprint $table) {
                $table->dropColumn('infodot_synced_at');
            });
        }
    }
};
