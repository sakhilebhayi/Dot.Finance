<?php

use App\Support\Database\Guards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (M-03, M-10): journal entries carry the version of the formula their hash was made with. Every existing entry
 * is version 1 (the default), so existing chains keep verifying; new entries are written as version 2, which also
 * covers memo, total and the line details. The SQLite append-only guard is recreated so the new column is frozen too.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('journal_entries', 'hash_version')) {
            Schema::table('journal_entries', fn (Blueprint $t) => $t->unsignedSmallInteger('hash_version')->default(1));
        }

        if (Guards::inTriggers()) {
            $this->sqliteGuard(true);
        }
    }

    public function down(): void
    {
        if (Guards::inTriggers()) {
            $this->sqliteGuard(false);
        }

        if (Schema::hasColumn('journal_entries', 'hash_version')) {
            Schema::table('journal_entries', fn (Blueprint $t) => $t->dropColumn('hash_version'));
        }
    }

    private function sqliteGuard(bool $withHashVersion): void
    {
        $msg = 'journal rows are append-only: post a reversing entry instead';
        $columns = ['user_id', 'team_id', 'entry_number', 'entry_date', 'period_id', 'source_type', 'source_id', 'source_version', 'memo', 'currency', 'total_cents', 'reverses_entry_id', 'posted_by_user_id', 'posted_at', 'posting_rule_version', 'entry_hash', 'prev_hash'];
        if ($withHashVersion) {
            $columns[] = 'hash_version';
        }
        $same = collect($columns)->map(fn ($c) => "OLD.{$c} IS NEW.{$c}")->implode(' AND ');

        DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_guard_update');
        Guards::install("CREATE TRIGGER journal_entries_guard_update BEFORE UPDATE ON journal_entries WHEN NOT (OLD.status = 'posted' AND NEW.status = 'reversed' AND OLD.reversed_by_entry_id IS NULL AND NEW.reversed_by_entry_id IS NOT NULL AND {$same}) BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
    }
};
