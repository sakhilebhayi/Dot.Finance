<?php

namespace App\Services\Integrations\Sheet;

use App\Models\ImportSource;
use App\Models\User;
use App\Support\Ledger\LedgerContext;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Registry;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * A company's workbooks in Dot.Sheet, as an import into its books uses them (R-81): read one sheet as rows, with no
 * download and upload in between. Dot.Sheet is asked in the person's own name, so they reach the workbooks they could
 * open there and nothing else. Reading changes nothing in the workbook, and Dot.Finance keeps the workbook's
 * reference and a checksum of what it read, never a copy of the workbook.
 *
 * Off unless Dot Connect is switched on, and only for a company's books (a personal ledger has no business behind it).
 */
class SheetWorkbooks
{
    public const PLATFORM = 'sheet';

    /** The same ceiling as an uploaded statement. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function available(User $user, LedgerContext $context): bool
    {
        return Connect::enabled() && filled($user->infodot_user_uuid) && $this->company($context) !== null;
    }

    /**
     * Workbooks the person can open, most recently changed first, each with its visible sheets.
     *
     * @return list<array{uuid: string, name: string, updated_at: string|null, sheets: list<array{id: int, name: string}>}>
     *
     * @throws SheetRefused
     */
    public function list(User $user, LedgerContext $context, string $search = ''): array
    {
        $answer = $this->ask(fn (PendingRequest $sheet) => $sheet->get('/workbooks', array_filter(['search' => $search, 'limit' => 50], fn ($value) => $value !== '')), $user, $context);

        $workbooks = [];
        foreach ((array) $answer->json('workbooks') as $workbook) {
            $sheets = [];
            foreach ((array) ($workbook['sheets'] ?? []) as $sheet) {
                if (isset($sheet['id'])) {
                    $sheets[] = ['id' => (int) $sheet['id'], 'name' => (string) ($sheet['name'] ?? 'Sheet')];
                }
            }

            if ($sheets !== [] && preg_match('/^[A-Za-z0-9-]{1,64}$/', (string) ($workbook['uuid'] ?? '')) === 1) {
                $workbooks[] = [
                    'uuid' => (string) $workbook['uuid'],
                    'name' => (string) ($workbook['name'] ?? 'Untitled workbook'),
                    'updated_at' => isset($workbook['updated_at']) ? (string) $workbook['updated_at'] : null,
                    'sheets' => $sheets,
                ];
            }
        }

        return $workbooks;
    }

    /**
     * One sheet as CSV, with where it came from. The checksum is worked out here from exactly what arrived, and must
     * match the one Dot.Sheet sent with it.
     *
     * @return array{csv: string, filename: string, source: array{platform: string, record_type: string, record_uuid: string, label: string, part: string, checksum: string, read_at: string}}
     *
     * @throws SheetRefused
     */
    public function read(User $user, LedgerContext $context, string $uuid, int $sheet): array
    {
        $answer = $this->ask(fn (PendingRequest $request) => $request->accept('text/csv')->get('/workbooks/'.rawurlencode($uuid).'/sheets/'.$sheet.'/csv'), $user, $context);
        $csv = $answer->body();

        if (strlen($csv) > self::MAX_BYTES) {
            throw new SheetRefused('That sheet is larger than 5 MB. Import it a part at a time.', 413);
        }

        $checksum = hash('sha256', $csv);

        if (! hash_equals($checksum, strtolower((string) $answer->header('X-Dot-Document-Checksum')))) {
            throw new SheetRefused('The sheet did not arrive whole, so nothing was read. Try again.', 502);
        }

        $workbook = $this->headerText($answer, 'X-Dot-Document-Name', 'Workbook');
        $part = $this->headerText($answer, 'X-Dot-Sheet-Name', 'Sheet');

        return [
            'csv' => $csv,
            'filename' => $workbook.' - '.$part.'.csv',
            'source' => [
                'platform' => self::PLATFORM,
                'record_type' => 'workbook',
                'record_uuid' => $uuid,
                'label' => $workbook,
                'part' => $part,
                'checksum' => $checksum,
                'read_at' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * Where the workbook an import came from opens for this person, or null when Dot.Sheet will not open it for them.
     * Only ever an address under Dot.Sheet's own, as InfoDot's registry gives it.
     *
     * @throws SheetRefused
     */
    public function openUrl(User $user, LedgerContext $context, ImportSource $source): ?string
    {
        if ($source->platform !== self::PLATFORM) {
            return null;
        }

        try {
            $answer = $this->ask(fn (PendingRequest $sheet) => $sheet->get('/open', ['type' => $source->record_type, 'uuid' => $source->record_uuid]), $user, $context, []);
        } catch (SheetRefused $e) {
            if (in_array($e->status, [403, 404], true)) {
                return null;
            }

            throw $e;
        }

        $url = (string) $answer->json('url');
        $base = rtrim(app(Registry::class)->url(self::PLATFORM), '/');

        return $base !== '' && str_starts_with($url, $base.'/') ? $url : null;
    }

    private function company(LedgerContext $context): ?string
    {
        $team = $context->isCompany() ? $context->team() : null;

        return $team !== null && ! $team->personal_team && filled($team->infodot_team_uuid) ? (string) $team->infodot_team_uuid : null;
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @param  list<string>  $scopes
     *
     * @throws SheetRefused
     */
    private function ask(callable $request, User $user, LedgerContext $context, array $scopes = ['documents.read']): Response
    {
        if (! $this->available($user, $context)) {
            throw new SheetRefused('Importing from Dot.Sheet is not available for this ledger.', 404);
        }

        try {
            $answer = $request(Connect::call(self::PLATFORM, $scopes, (string) $user->infodot_user_uuid, $this->company($context)));
        } catch (ConnectUnavailable|ConnectionException $e) {
            Log::notice('Dot.Sheet could not be asked for a workbook.', ['reason' => $e instanceof ConnectUnavailable ? $e->reason : 'unreachable']);

            throw new SheetRefused('Dot.Sheet could not be reached. Try again in a moment, or upload a CSV file instead.');
        }

        if ($answer->successful()) {
            return $answer;
        }

        throw match (true) {
            $answer->status() === 403 => new SheetRefused('You do not have access to this company\'s workbooks in Dot.Sheet.', 403),
            $answer->status() === 404 => new SheetRefused('Dot.Sheet no longer has that sheet, or it is not yours to open.', 404),
            $answer->status() === 413 => new SheetRefused('That sheet is larger than 5 MB. Import it a part at a time.', 413),
            default => new SheetRefused('Dot.Sheet could not be reached. Try again in a moment, or upload a CSV file instead.'),
        };
    }

    private function headerText(Response $answer, string $header, string $fallback): string
    {
        $text = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', rawurldecode((string) $answer->header($header))) ?? '');

        return $text === '' ? $fallback : mb_substr($text, 0, 120);
    }
}
