<?php

namespace App\Services\GigEscrow;

use App\Models\GigEscrow\GigEscrowCharge;
use App\Models\GigEscrow\GigEscrowMovement;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies one verified-signature Paystack event to the gig escrow books (R-76). The webhook controller asks claims() first, so
 * licence events never reach here and gig events never reach the licence processor.
 *
 *  - charge.success: re-verified with transaction/verify. The charge becomes paid only when Paystack says success with exactly
 *    total_cents in the charge's currency; anything else is flagged for a person and ignored (never paid on the webhook body alone).
 *  - transfer.success / transfer.failed / transfer.reversed: settle the release or payout with our transfer reference.
 *  - refund.processed / refund.failed: settle the refund (by Paystack's refund id, else by transaction and amount).
 */
final class GigEscrowWebhookProcessor
{
    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    public function __construct(private readonly PaystackGateway $paystack, private readonly GigEscrow $escrow, private readonly GigEscrowOutbox $outbox) {}

    /** Whether this event is about gig escrow money. @param array<string, mixed> $data */
    public function claims(string $event, array $data): bool
    {
        if (str_starts_with($event, 'transfer.')) {
            return true; // licences never make transfers
        }

        if ($event === 'charge.success') {
            $gigRef = $this->metadata($data)['gig_ref'] ?? null;

            return (is_string($gigRef) && $gigRef !== '') || GigEscrowCharge::query()->where('paystack_reference', (string) ($data['reference'] ?? ''))->exists();
        }

        if (str_starts_with($event, 'refund.')) {
            return GigEscrowCharge::query()->where('paystack_reference', $this->refundTransaction($data))->exists();
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return string processed|ignored
     *
     * @throws PaystackException when verification could not be done: the delivery must be retried
     */
    public function handle(string $event, array $data): string
    {
        return match ($event) {
            'charge.success' => $this->chargeSuccess($data),
            'transfer.success' => $this->transfer($data, GigEscrowMovement::SUCCEEDED),
            'transfer.failed' => $this->transfer($data, GigEscrowMovement::FAILED),
            'transfer.reversed' => $this->transfer($data, GigEscrowMovement::REVERSED),
            'refund.processed' => $this->refund($data, GigEscrowMovement::SUCCEEDED),
            'refund.failed' => $this->refund($data, GigEscrowMovement::FAILED),
            'refund.pending', 'refund.processing' => $this->refundProgress($data),
            default => self::IGNORED,
        };
    }

    /** @param  array<string, mixed>  $data */
    private function chargeSuccess(array $data): string
    {
        $reference = (string) ($data['reference'] ?? '');
        $charge = $reference === '' ? null : GigEscrowCharge::query()->where('paystack_reference', $reference)->first();

        if ($charge === null) {
            Log::warning('Paystack charge for a gig that Finance does not know.', ['reference' => mb_substr($reference, 0, 100)]);

            return self::IGNORED;
        }

        if ($charge->status === GigEscrowCharge::PAID) {
            return self::IGNORED;
        }

        $tx = $this->paystack->verifyTransaction($reference); // PaystackException propagates: the delivery is retried

        if ($tx['status'] === 'failed') {
            return $this->chargeFailed($charge);
        }

        if ($tx['status'] !== 'success') {
            throw new PaystackException('Transaction is not successful at Paystack (status '.$tx['status'].').', null, true);
        }

        $metaGig = $tx['metadata']['gig_ref'] ?? null;

        if ($tx['amount_minor'] !== $charge->total_cents || $tx['currency'] !== $charge->currency || (is_string($metaGig) && strtolower($metaGig) !== $charge->gig_ref)) {
            $charge->forceFill(['needs_review' => true])->save();
            Log::warning('Gig escrow payment does not match the charge; not marked paid.', [
                'gig_ref' => $charge->gig_ref, 'paid_cents' => $tx['amount_minor'], 'total_cents' => $charge->total_cents, 'currency' => $tx['currency'],
            ]);

            return self::IGNORED;
        }

        return DB::transaction(function () use ($charge, $tx) {
            $locked = GigEscrowCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === GigEscrowCharge::PAID) {
                return self::IGNORED;
            }

            // Paid after InfoDot cancelled (an old checkout link): the money is real, so it is held and reported; a person decides.
            $afterCancel = $locked->status === GigEscrowCharge::CANCELLED;

            $locked->forceFill([
                'status' => GigEscrowCharge::PAID, 'paid_cents' => $tx['amount_minor'], 'paid_at' => $this->time($tx['paid_at']) ?? now(),
                'needs_review' => $locked->needs_review || $afterCancel,
            ])->save();

            if ($afterCancel) {
                Log::warning('A cancelled gig was paid; held and reported to InfoDot for a refund decision.', ['gig_ref' => $locked->gig_ref]);
            }

            $this->outbox->emit('charge.paid', $locked->gig_ref, $locked->total_cents, null, 'charge.paid:'.$locked->gig_ref);

            return self::PROCESSED;
        });
    }

    private function chargeFailed(GigEscrowCharge $charge): string
    {
        return DB::transaction(function () use ($charge) {
            $locked = GigEscrowCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== GigEscrowCharge::PENDING) {
                return self::IGNORED;
            }

            $locked->forceFill(['status' => GigEscrowCharge::FAILED])->save();
            $this->outbox->emit('charge.failed', $locked->gig_ref, $locked->total_cents, null, 'charge.failed:'.$locked->gig_ref);

            return self::PROCESSED;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function transfer(array $data, string $status): string
    {
        $reference = (string) ($data['reference'] ?? '');
        $movement = $reference === '' ? null : GigEscrowMovement::query()->whereIn('kind', [GigEscrowMovement::RELEASE, GigEscrowMovement::PAYOUT])->where('paystack_reference', $reference)->first();

        if ($movement === null) {
            return self::IGNORED; // not one of ours
        }

        if ($status === GigEscrowMovement::SUCCEEDED && isset($data['amount']) && is_numeric($data['amount']) && (int) $data['amount'] !== $movement->amount_cents) {
            $movement->forceFill(['needs_review' => true])->save();
            Log::warning('Paystack transfer amount does not match the release or payout; not settled.', ['reference' => $reference]);

            return self::IGNORED;
        }

        if ($movement->paystack_code === null && is_string($data['transfer_code'] ?? null)) {
            $movement->forceFill(['paystack_code' => $data['transfer_code']])->save();
        }

        $reason = $status === GigEscrowMovement::SUCCEEDED ? null : 'Paystack transfer '.($status === GigEscrowMovement::REVERSED ? 'reversed' : 'failed');

        return $this->escrow->settle($movement, $status, $reason) ? self::PROCESSED : self::IGNORED;
    }

    /** @param  array<string, mixed>  $data */
    private function refund(array $data, string $status): string
    {
        $movement = $this->refundMovement($data);

        if ($movement === null) {
            Log::warning('Paystack refund event for a gig charge matches no pending refund.', ['transaction' => mb_substr($this->refundTransaction($data), 0, 100)]);

            return self::IGNORED;
        }

        $this->rememberRefundId($movement, $data);

        return $this->escrow->settle($movement, $status, $status === GigEscrowMovement::FAILED ? 'Paystack refund failed' : null) ? self::PROCESSED : self::IGNORED;
    }

    /** @param  array<string, mixed>  $data */
    private function refundProgress(array $data): string
    {
        $movement = $this->refundMovement($data);

        if ($movement === null) {
            return self::IGNORED;
        }

        $this->rememberRefundId($movement, $data);

        return self::PROCESSED;
    }

    /** @param  array<string, mixed>  $data */
    private function refundMovement(array $data): ?GigEscrowMovement
    {
        $charge = GigEscrowCharge::query()->where('paystack_reference', $this->refundTransaction($data))->first();

        if ($charge === null) {
            return null;
        }

        $refunds = GigEscrowMovement::query()->where('gig_escrow_charge_id', $charge->id)->where('kind', GigEscrowMovement::REFUND);
        $id = isset($data['id']) ? (string) $data['id'] : null;

        if ($id !== null && $id !== '') {
            $byId = (clone $refunds)->where('paystack_code', $id)->first();

            if ($byId !== null) {
                return $byId;
            }
        }

        $pending = (clone $refunds)->where('status', GigEscrowMovement::PENDING)->orderBy('id')->get();
        $amount = isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : null;

        if ($amount !== null) {
            $sameAmount = $pending->filter(fn (GigEscrowMovement $m) => $m->amount_cents === $amount && ($m->paystack_code === null || $m->paystack_code === $id));

            return $sameAmount->first();
        }

        return $pending->count() === 1 ? $pending->first() : null;
    }

    /** @param  array<string, mixed>  $data */
    private function rememberRefundId(GigEscrowMovement $movement, array $data): void
    {
        if ($movement->paystack_code === null && isset($data['id']) && (string) $data['id'] !== '') {
            $movement->forceFill(['paystack_code' => (string) $data['id']])->save();
        }
    }

    /** @param  array<string, mixed>  $data */
    private function refundTransaction(array $data): string
    {
        $ref = $data['transaction_reference'] ?? $data['transaction']['reference'] ?? '';

        return is_string($ref) ? $ref : '';
    }

    /** Paystack sends metadata as an object or as a JSON string. @param array<string, mixed> $data @return array<string, mixed> */
    private function metadata(array $data): array
    {
        $meta = $data['metadata'] ?? null;

        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    private function time(?string $value): ?CarbonImmutable
    {
        try {
            return $value === null || $value === '' ? null : CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
