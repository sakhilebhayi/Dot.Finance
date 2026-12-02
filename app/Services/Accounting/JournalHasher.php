<?php

namespace App\Services\Accounting;

use InvalidArgumentException;

/**
 * The one place that turns a journal entry's content into its chained hash, used by the poster (when it writes an
 * entry) and by the verifier (when it recomputes one from what is stored).
 *
 * Versions:
 *  - 1: the original formula. Covers the ledger, number, date, source, currency and each line's account, amounts,
 *       original-currency facts, cash account and category. It leaves out memo, total, reversal link, party, tax code,
 *       dimension and line description. Entries written before version 2 keep it, so their chains still verify.
 *  - 2: everything in version 1 plus the memo, the stored total, the reversal link and, per line, the party, tax code,
 *       dimension and description.
 *
 * The rows an entry was written with are never rewritten: an entry is verified by the version it carries.
 *
 * @phpstan-type EntryShape array{number: int, date: string, source_type: string, source_id: string, source_version: int, currency: string, memo: string, total: int, reverses: ?int}
 * @phpstan-type LineShape array{account: int, debit: int, credit: int, txn_currency: ?string, txn_amount: ?int, fx_rate: ?int, cash_account: ?int, category: ?int, party: ?int, tax_code: ?int, dimension: ?string, description: ?string}
 */
final class JournalHasher
{
    public const CURRENT = 2;

    /**
     * @param  EntryShape  $entry
     * @param  list<LineShape>  $lines  in line order
     */
    public static function compute(int $version, ?string $previous, string $ledgerKey, array $entry, array $lines): string
    {
        return match ($version) {
            1 => self::v1($previous, $ledgerKey, $entry, $lines),
            2 => self::v2($previous, $ledgerKey, $entry, $lines),
            default => throw new InvalidArgumentException("Unknown journal hash version {$version}."),
        };
    }

    private static function v1(?string $previous, string $ledgerKey, array $e, array $lines): string
    {
        $parts = [];
        foreach ($lines as $l) {
            $parts[] = implode(':', [$l['account'], $l['debit'], $l['credit'], $l['txn_currency'], $l['txn_amount'], $l['fx_rate'], $l['cash_account'], $l['category']]);
        }

        return hash('sha256', implode('|', [
            $previous ?? '', $ledgerKey, $e['number'], $e['date'], $e['source_type'], $e['source_id'],
            $e['source_version'], $e['currency'], implode(',', $parts),
        ]));
    }

    private static function v2(?string $previous, string $ledgerKey, array $e, array $lines): string
    {
        return hash('sha256', 'v2|'.json_encode([
            $previous ?? '', $ledgerKey, $e['number'], $e['date'], $e['source_type'], (string) $e['source_id'],
            $e['source_version'], $e['currency'], $e['memo'], $e['total'], $e['reverses'],
            array_map(fn (array $l) => [
                $l['account'], $l['debit'], $l['credit'], $l['txn_currency'], $l['txn_amount'], $l['fx_rate'],
                $l['cash_account'], $l['category'], $l['party'], $l['tax_code'], $l['dimension'], $l['description'],
            ], $lines),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
