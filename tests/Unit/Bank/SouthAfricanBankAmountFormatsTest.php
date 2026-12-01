<?php

namespace Tests\Unit\Bank;

use App\Services\Bank\Parsing\RawStatement;
use App\Services\Bank\StatementInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * EA-1 (M-01): a sign written after the amount, or as DR/CR, must reach the ledger as the sign it is, for every
 * amount style South African bank exports use. Money out is negative, money in is positive.
 */
class SouthAfricanBankAmountFormatsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function styles(): array
    {
        return [
            'Standard Bank leading minus, space grouped' => ['-1 200.00', 'en', -120_000],
            'Nedbank trailing minus' => ['1,200.00-', 'en', -120_000],
            'Absa trailing minus, comma decimal' => ['1 200,00-', 'eu', -120_000],
            'Absa credit has no sign' => ['1 200,00', 'eu', 120_000],
            'FNB DR suffix' => ['1,200.00 DR', 'en', -120_000],
            'FNB Cr suffix, mixed case' => ['1,200.00 Cr', 'en', 120_000],
            'Capitec rand prefix with minus' => ['-R1,200.00', 'en', -120_000],
            'Discovery rand prefix, trailing minus' => ['R1,200.00-', 'en', -120_000],
            'Investec DR prefix' => ['DR 1,200.00', 'en', -120_000],
            'Investec CR prefix' => ['CR 1,200.00', 'en', 120_000],
            'brackets' => ['(1,200.00)', 'en', -120_000],
            'DR with no space' => ['1200.00DR', 'en', -120_000],
        ];
    }

    #[DataProvider('styles')]
    public function test_the_amount_column_keeps_its_sign(string $cell, string $locale, int $cents): void
    {
        $row = array_merge(RawStatement::blankRow(2), ['raw_date' => '2026-04-02', 'description' => 'Row', 'raw_amount' => $cell]);
        $out = (new StatementInterpreter)->interpret(new RawStatement('csv', [$row]), 'ymd', $locale);

        $this->assertNull($out['rows'][0]['error']);
        $this->assertSame($cents, $out['rows'][0]['cents']);
    }

    public function test_a_row_with_two_conflicting_signs_is_refused_not_guessed(): void
    {
        $row = array_merge(RawStatement::blankRow(2), ['raw_date' => '2026-04-02', 'description' => 'Row', 'raw_amount' => '-35.00 CR']);
        $out = (new StatementInterpreter)->interpret(new RawStatement('csv', [$row]), 'ymd', 'en');

        $this->assertNull($out['rows'][0]['cents']);
        $this->assertNotNull($out['rows'][0]['error']);
    }

    public function test_a_balance_written_with_dr_is_negative(): void
    {
        $row = array_merge(RawStatement::blankRow(2), ['raw_date' => '2026-04-02', 'description' => 'Row', 'raw_amount' => '10.00', 'raw_balance' => '500.00 DR']);
        $out = (new StatementInterpreter)->interpret(new RawStatement('csv', [$row]), 'ymd', 'en');

        $this->assertSame(-50_000, $out['rows'][0]['balance']);
    }
}
