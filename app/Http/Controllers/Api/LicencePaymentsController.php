<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Licences\LicenceBatch;
use App\Models\Licences\LicencePayment;
use App\Services\Licences\LicenceInvoicer;
use App\Services\Licences\LicenceSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/licences/payments/{team_uuid}: the licence payments Finance holds for one InfoDot company, newest first, each with the tax
 * invoice Finance issued for it (number and status) and what was refunded, for the company's billing page (commercial readiness C4).
 * Signed over the method and path with the InfoDot secret, so a captured read cannot be replayed against another company. Read-only.
 *
 * Nothing about the card, the payer or the seller's books beyond the invoice number and status is returned. A company Finance holds
 * nothing for answers 200 with an empty list (unlike the entitlement read), so the page can say "no payments yet".
 */
class LicencePaymentsController extends Controller
{
    /** The most payments returned. */
    private const LIMIT = 50;

    public function __invoke(Request $request, string $teamUuid, LicenceInvoicer $invoicer): JsonResponse
    {
        if (! LicenceSignature::valid($request, config('licences.infodot_secret'), (int) config('licences.tolerance_seconds', 300), bindPath: true)) {
            return response()->json(['error' => 'invalid_request'], 401);
        }

        // C8: platform plans share the batches table; this read is the licence billing record only.
        $batchIds = LicenceBatch::query()->where('team_uuid', strtolower($teamUuid))->where('product', LicenceBatch::LICENCES)->pluck('id');
        $payments = LicencePayment::query()->whereIn('licence_batch_id', $batchIds)->where('status', '!=', 'unmatched')
            ->with('batch:id,batch_uuid,quantity,interval_raw')->orderByDesc('paid_at')->orderByDesc('id')->limit(self::LIMIT)->get();

        // The invoice lives in the seller's books; it is read through the scoped model there, and only its number and status leave Finance.
        $invoices = $invoicer->numbers($payments->pluck('sales_document_id')->filter()->map(fn ($id) => (int) $id)->values()->all());

        return response()->json([
            'team_uuid' => strtolower($teamUuid),
            'payments' => $payments->map(function (LicencePayment $p) use ($invoices) {
                $invoice = $p->sales_document_id !== null ? ($invoices[$p->sales_document_id] ?? null) : null;

                return [
                    'paid_at' => $p->paid_at->toIso8601String(),
                    'kind' => $p->kind,
                    'amount_minor' => $p->amount_minor,
                    'refunded_minor' => $p->refunded_minor,
                    'currency' => $p->currency,
                    'status' => $p->status,
                    'period_start' => $p->period_start?->toDateString(),
                    'period_end' => $p->period_end?->toDateString(),
                    'batch_uuid' => $p->batch?->batch_uuid,
                    'quantity' => $p->batch?->quantity,
                    'interval' => $p->batch?->interval_raw,
                    'invoice' => $invoice,
                ];
            })->values()->all(),
        ]);
    }
}
