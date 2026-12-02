<?php

namespace App\Services\Privacy;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-7 (D-02, POPIA s23): everything Dot.Finance holds about one person, as a JSON document they can keep: their profile, the companies they belong
 * to, and what they entered or did in their own personal ledger and activity. It is read from every table that carries their id, so a table
 * added later is included without anyone remembering to list it.
 *
 * What it leaves out, and says so in the file: a company's own books (those belong to the company, whose owner can export them), secrets and
 * password hashes, and values stored encrypted (the key is not part of an export; the file names them as held encrypted). Nothing here changes data.
 */
final class PersonalDataExport
{
    /** Columns never written to an export, whatever the table. */
    private const SECRET_COLUMNS = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'token', 'token_hash', 'secret', 'api_token'];

    /** Tables that are infrastructure, not personal data: sessions, queues, caches, tokens and migration bookkeeping. */
    private const SKIPPED_TABLES = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations', 'password_reset_tokens', 'personal_access_tokens', 'team_invitations'];

    /** Columns kept as ciphertext at rest: named in the file, never decrypted into it. */
    private const ENCRYPTED_COLUMNS = ['payload', 'bank_account_number', 'employee_name'];

    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $tables = [];

        foreach (Schema::getTableListing() as $table) {
            $table = preg_replace('/^.*\./', '', $table);
            if (in_array($table, self::SKIPPED_TABLES, true) || $table === 'users') {
                continue;
            }

            $columns = Schema::getColumnListing($table);
            $rows = $this->rowsFor($table, $columns, $user);
            if ($rows !== []) {
                $tables[$table] = $rows;
            }
        }

        return [
            'about' => 'Everything Dot.Finance holds about you, exported at '.now()->toIso8601String().'. The books of a company are not in this file (they belong to the company, and its owner can export them). Passwords, sign-in secrets and values stored encrypted are left out or marked as held encrypted.',
            'profile' => collect($user->only(['id', 'name', 'email', 'created_at', 'updated_at', 'email_verified_at']))->all(),
            'companies' => DB::table('team_user')->where('user_id', $user->id)->get(['team_id', 'role'])->map(fn ($m) => ['company_id' => $m->team_id, 'role' => $m->role])->all(),
            'tables' => $tables,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function rowsFor(string $table, array $columns, User $user): array
    {
        if (! in_array('user_id', $columns, true)) {
            return [];
        }

        $query = DB::table($table)->where('user_id', $user->id);
        // The person's own ledger only: a row that also names a company is that company's record, and is not exported here.
        if (in_array('team_id', $columns, true)) {
            $query->whereNull('team_id');
        }

        return $query->limit(50000)->get()->map(function ($row) {
            $out = [];
            foreach ((array) $row as $column => $value) {
                if (in_array($column, self::SECRET_COLUMNS, true)) {
                    continue;
                }
                $out[$column] = in_array($column, self::ENCRYPTED_COLUMNS, true) && $value !== null ? '(held encrypted)' : $value;
            }

            return $out;
        })->all();
    }
}
