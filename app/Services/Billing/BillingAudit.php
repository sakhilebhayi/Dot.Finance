<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingAuditEntry;
use App\Models\Shared\Currency;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The billing audit chain (central billing 2g), the same idea as the journals' hash chain: each row's hash covers its own content
 * and the hash of the row before, so a changed, removed or inserted row breaks every hash after it. Rows are written by the services
 * (never by controllers) and hold no emails, secrets or tokens: subjects are named by id or code, people by user id.
 *
 * Version 1 hash: sha256 over the lines version, previous hash, sequence, action, subject type, subject id, actor, recorded at
 * (UTC, seconds) and the details text, joined by a newline. The details are stored as the exact text that was hashed.
 */
final class BillingAudit
{
    public const VERSION = 1;

    /** @param  array<string, scalar|null|array<array-key, scalar|null>>  $details */
    public function record(string $action, string $subjectType, string $subjectId, string $actor, array $details = []): BillingAuditEntry
    {
        $text = self::canonical($details);

        return DB::transaction(function () use ($action, $subjectType, $subjectId, $actor, $text): BillingAuditEntry {
            self::waitForTurn();

            return $this->write($action, $subjectType, $subjectId, $actor, $text);
        });
    }

    private function write(string $action, string $subjectType, string $subjectId, string $actor, string $text): BillingAuditEntry
    {
        for ($attempt = 0; ; $attempt++) {
            $last = BillingAuditEntry::query()->orderByDesc('sequence')->first(['sequence', 'entry_hash']);
            $last = $last instanceof BillingAuditEntry ? $last : null;
            $sequence = ($last === null ? 0 : $last->sequence) + 1;
            $at = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
            $row = [
                'sequence' => $sequence, 'action' => mb_substr($action, 0, 60), 'subject_type' => mb_substr($subjectType, 0, 40),
                'subject_id' => mb_substr($subjectId, 0, 64), 'actor' => mb_substr($actor, 0, 120), 'details' => $text, 'recorded_at' => $at,
                'prev_hash' => $last?->entry_hash, 'hash_version' => self::VERSION,
            ];
            $row['entry_hash'] = self::hash($row);

            try {
                // Its own savepoint: callers write audit rows inside their transactions, which a sequence clash must not abort.
                return DB::transaction(function () use ($row) {
                    $entry = new BillingAuditEntry($row + ['created_at' => now()]);
                    $entry->save();

                    return $entry;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Billing numbers its audit lines and its messages one after the other, so only one is written at a time. SQLite works that way by itself. On
     * PostgreSQL and MariaDB everyone holds the same row until their change is saved: the rand's, because it is always there (a migration makes it),
     * never changes, and is not what an audit line or a message points at. Trying again on a clash stays, in case it is missing.
     */
    public static function waitForTurn(): void
    {
        Currency::query()->where('code', 'ZAR')->lockForUpdate()->value('code');
    }

    /** How an audit row names a Finance person: by user id only. */
    public static function user(User $user): string
    {
        return 'user:'.$user->id;
    }

    /**
     * Walks the whole chain in order. Returns the problems found (empty when intact), at most 25.
     *
     * @return list<string>
     */
    public function verify(): array
    {
        $problems = [];
        $previous = null;
        $expected = 1;

        BillingAuditEntry::query()->orderBy('sequence')->chunk(1000, function ($rows) use (&$problems, &$previous, &$expected) {
            foreach ($rows as $row) {
                if ($row->sequence !== $expected) {
                    $problems[] = "Row {$expected} is missing (found {$row->sequence}).";
                }
                if ($row->prev_hash !== $previous) {
                    $problems[] = "Row {$row->sequence} does not follow the hash of the row before it.";
                }
                if (! hash_equals($row->entry_hash, self::hash($row->only(['sequence', 'action', 'subject_type', 'subject_id', 'actor', 'details', 'recorded_at', 'prev_hash', 'hash_version'])))) {
                    $problems[] = "Row {$row->sequence} no longer matches its own hash: it was changed after it was written.";
                }
                $previous = $row->entry_hash;
                $expected = $row->sequence + 1;
            }
        });

        return array_slice($problems, 0, 25);
    }

    /** @param  array<string, mixed>  $row */
    public static function hash(array $row): string
    {
        return hash('sha256', implode("\n", [
            (int) $row['hash_version'], (string) ($row['prev_hash'] ?? ''), (int) $row['sequence'], (string) $row['action'], (string) $row['subject_type'],
            (string) $row['subject_id'], (string) $row['actor'], (string) $row['recorded_at'], (string) $row['details'],
        ]));
    }

    /** @param  array<string, mixed>  $details */
    public static function canonical(array $details): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map(fn ($v) => is_array($v) ? $sort($v) : $v, $value);
        };

        return (string) json_encode($sort($details), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
