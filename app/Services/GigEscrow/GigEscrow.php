<?php

namespace App\Services\GigEscrow;

use App\Models\GigEscrow\GigEscrowCharge;
use App\Models\GigEscrow\GigEscrowMovement;
use App\Models\GigEscrow\GigEscrowRecipient;
use App\Services\Paystack\CommercialGate;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The money rules of R-76 gig escrow. Every method answers [http status, json body] as the contract states them.
 *
 * Invariants:
 *  - A charge is `paid` only after Paystack's verify call confirms status success, the exact total_cents and the currency.
 *  - Releases never exceed price_cents (the fee stays with the platform) and releases + refunds never exceed total_cents. Both are
 *    checked under a lock on the charge, counting every movement that has not failed (a pending one has its money reserved).
 *  - Releases are idempotent on release_key, refunds on refund_key. A release carries a deterministic Paystack transfer reference, so
 *    a retry after an unclear failure first asks Paystack about that reference and never pays twice. A refund is sent to Paystack
 *    only by the request that created it; an unclear failure is flagged for a person and settled by Paystack's refund webhook.
 *  - Payouts (partner commissions) are platform transfers not tied to a charge, idempotent on payout_ref, retry-safe like releases.
 *  - No bank account number is stored or logged: it goes to Paystack once. Only a keyed fingerprint is kept, for idempotency.
 */
final class GigEscrow
{
    public function __construct(private readonly PaystackGateway $paystack, private readonly GigEscrowOutbox $outbox) {}

    /** @return array{0: int, 1: array<string, mixed>} */
    public function banks(): array
    {
        $currency = (string) config('gig_escrow.currency', 'ZAR');
        $key = 'gig_escrow:banks:'.$currency;
        $banks = Cache::get($key);

        if (! is_array($banks)) {
            try {
                $banks = $this->paystack->listBanks($currency);
            } catch (PaystackException $e) {
                Log::warning('Gig escrow bank list could not be read from Paystack.', ['status' => $e->httpStatus, 'transient' => $e->transient]);

                return [503, ['error' => 'provider_unavailable']];
            }

            if ($banks !== []) {
                Cache::put($key, $banks, (int) config('gig_escrow.banks_cache_seconds', 86400));
            }
        }

        return [200, ['banks' => array_values($banks)]];
    }

    /**
     * @param  array{earner_ref: string, name: string, bank_code: string, account_number: string}  $in
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function recipient(array $in): array
    {
        $earner = strtolower($in['earner_ref']);
        $bank = $in['bank_code'];
        $account = $in['account_number'];
        $fingerprint = hash_hmac('sha256', $bank.'|'.$account, (string) config('app.key'));

        $existing = GigEscrowRecipient::query()->where('earner_ref', $earner)->where('account_fingerprint', $fingerprint)->first();

        if ($existing === null) {
            try {
                $created = $this->paystack->createTransferRecipient((string) config('gig_escrow.recipient_type', 'basa'), $in['name'], $account, $bank, (string) config('gig_escrow.currency', 'ZAR'));
            } catch (PaystackException $e) {
                // Paystack's message can echo what was sent: only the status is logged, never the message or the request.
                Log::warning('Gig escrow recipient could not be created at Paystack.', ['earner_ref' => $earner, 'status' => $e->httpStatus, 'transient' => $e->transient]);

                return $e->transient || $e->httpStatus === null ? [503, ['error' => 'provider_unavailable']] : [422, ['error' => 'recipient_refused']];
            }

            try {
                $existing = GigEscrowRecipient::query()->create([
                    'earner_ref' => $earner, 'recipient_code' => $created['recipient_code'], 'last4' => substr($account, -4), 'bank_code' => $bank,
                    'account_fingerprint' => $fingerprint, 'active' => true,
                ]);
            } catch (UniqueConstraintViolationException) {
                $existing = GigEscrowRecipient::query()->where('earner_ref', $earner)->where('account_fingerprint', $fingerprint)->firstOrFail();
            }
        }

        DB::transaction(function () use ($existing, $earner) {
            GigEscrowRecipient::query()->where('earner_ref', $earner)->whereKeyNot($existing->id)->where('active', true)->update(['active' => false]);
            $existing->forceFill(['active' => true])->save();
        });

        return [200, ['recipient_id' => $existing->id, 'last4' => $existing->last4, 'bank_code' => $existing->bank_code]];
    }

    /**
     * @param  array{gig_ref: string, business_ref: string, payer_email: string, price_cents: int, fee_cents: int, total_cents: int, currency: string, description: ?string, return_url: ?string}  $in
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function charge(array $in): array
    {
        // InfoDot commercial readiness: a live key starts no new charge until InfoDot is live. Releases, refunds and payouts of money
        // already held are not held back.
        if (! app(CommercialGate::class)->mayStartPayments()) {
            return [503, ['error' => 'payments_unavailable']];
        }

        $gigRef = strtolower($in['gig_ref']);
        $charge = GigEscrowCharge::query()->where('gig_ref', $gigRef)->first();

        if ($charge === null) {
            try {
                $charge = GigEscrowCharge::query()->create([
                    'gig_ref' => $gigRef, 'business_ref' => strtolower($in['business_ref']), 'price_cents' => $in['price_cents'], 'fee_cents' => $in['fee_cents'],
                    'total_cents' => $in['total_cents'], 'currency' => $in['currency'], 'description' => $in['description'] ?? null, 'return_url' => $in['return_url'] ?? null,
                    'paystack_reference' => $this->newReference(), 'status' => GigEscrowCharge::PENDING,
                ]);
            } catch (UniqueConstraintViolationException) {
                $charge = GigEscrowCharge::query()->where('gig_ref', $gigRef)->firstOrFail();
            }
        }

        $sameTerms = $charge->business_ref === strtolower($in['business_ref']) && $charge->price_cents === $in['price_cents']
            && $charge->fee_cents === $in['fee_cents'] && $charge->total_cents === $in['total_cents'] && $charge->currency === $in['currency'];

        if (! $sameTerms) {
            return [409, ['error' => 'gig_conflict']];
        }

        if ($charge->status === GigEscrowCharge::CANCELLED) {
            return [409, ['error' => 'charge_cancelled', 'status' => $charge->status]];
        }

        if ($charge->status === GigEscrowCharge::PENDING && $charge->authorization_url === null) {
            // Never started at Paystack, or the answer was lost. Nobody holds a checkout link for the old reference, so a fresh one is safe.
            if ($charge->wasRecentlyCreated === false) {
                $charge->forceFill(['paystack_reference' => $this->newReference()])->save();
            }

            try {
                $started = $this->paystack->initializeTransaction($in['payer_email'], $charge->total_cents, $charge->currency, $charge->paystack_reference, null, $charge->return_url, [
                    'kind' => 'gig_escrow', 'gig_ref' => $charge->gig_ref, 'business_ref' => $charge->business_ref, 'description' => $charge->description,
                ]);
            } catch (PaystackException $e) {
                Log::warning('Gig escrow checkout could not be started at Paystack.', ['gig_ref' => $charge->gig_ref, 'status' => $e->httpStatus, 'transient' => $e->transient]);

                return [503, ['error' => 'provider_unavailable']];
            }

            $charge->forceFill(['authorization_url' => $started['authorization_url']])->save();
        }

        return [200, ['reference' => $charge->paystack_reference, 'authorization_url' => $charge->authorization_url, 'status' => $charge->status]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function cancel(string $gigRef): array
    {
        $charge = GigEscrowCharge::query()->where('gig_ref', strtolower($gigRef))->first();

        if ($charge === null) {
            return [404, ['error' => 'unknown_gig']];
        }

        return DB::transaction(function () use ($charge) {
            $locked = GigEscrowCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === GigEscrowCharge::PAID) {
                return [409, ['error' => 'already_paid', 'status' => $locked->status]];
            }

            if ($locked->status !== GigEscrowCharge::CANCELLED) {
                $locked->forceFill(['status' => GigEscrowCharge::CANCELLED, 'cancelled_at' => now()])->save();
            }

            return [200, ['status' => GigEscrowCharge::CANCELLED]];
        });
    }

    /**
     * @param  array{recipient_id: int, amount_cents: int, release_key: string}  $in
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function release(string $gigRef, array $in): array
    {
        $charge = GigEscrowCharge::query()->where('gig_ref', strtolower($gigRef))->first();

        if ($charge === null) {
            return [404, ['error' => 'unknown_gig']];
        }

        $key = strtolower($in['release_key']);
        $recipient = GigEscrowRecipient::query()->find($in['recipient_id']);

        if ($recipient === null) {
            return [422, ['error' => 'unknown_recipient']];
        }

        $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::RELEASE)->where('idempotency_key', $key)->first();

        if ($replay === null) {
            $created = DB::transaction(function () use ($charge, $recipient, $in, $key) {
                $locked = GigEscrowCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== GigEscrowCharge::PAID) {
                    return [409, ['error' => 'not_paid', 'status' => $locked->status]];
                }

                if (! $recipient->active) {
                    return [409, ['error' => 'recipient_inactive']];
                }

                $releasable = $locked->price_cents - $locked->committedCents();
                $room = $locked->total_cents - $locked->committedCents();

                if ($in['amount_cents'] > $releasable || $in['amount_cents'] > $room) {
                    return [409, ['error' => 'exceeds_releasable', 'releasable_cents' => max(0, min($releasable, $room))]];
                }

                try {
                    return DB::transaction(fn () => GigEscrowMovement::query()->create([
                        'gig_escrow_charge_id' => $locked->id, 'kind' => GigEscrowMovement::RELEASE, 'idempotency_key' => $key, 'amount_cents' => $in['amount_cents'],
                        'gig_escrow_recipient_id' => $recipient->id, 'status' => GigEscrowMovement::PENDING, 'paystack_reference' => 'gigrel_'.substr(hash('sha256', $key), 0, 32),
                    ]));
                } catch (UniqueConstraintViolationException) {
                    return null; // the same key won a race: answered as a replay below
                }
            });

            if (is_array($created)) {
                return $created;
            }

            if ($created instanceof GigEscrowMovement) {
                return $this->sendTransfer($created, $charge, $recipient);
            }

            $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::RELEASE)->where('idempotency_key', $key)->firstOrFail();
        }

        if ($replay->gig_escrow_charge_id !== $charge->id || $replay->amount_cents !== $in['amount_cents'] || $replay->gig_escrow_recipient_id !== $recipient->id) {
            return [409, ['error' => 'key_conflict']];
        }

        if ($replay->status === GigEscrowMovement::PENDING && $replay->paystack_code === null) {
            return $this->sendTransfer($replay, $charge, $recipient); // the first try never got a clear answer
        }

        return [200, ['status' => $replay->publicStatus()]];
    }

    /**
     * @param  array{amount_cents: int, refund_key: string}  $in
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function refund(string $gigRef, array $in): array
    {
        $charge = GigEscrowCharge::query()->where('gig_ref', strtolower($gigRef))->first();

        if ($charge === null) {
            return [404, ['error' => 'unknown_gig']];
        }

        $key = strtolower($in['refund_key']);
        $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::REFUND)->where('idempotency_key', $key)->first();

        if ($replay === null) {
            $created = DB::transaction(function () use ($charge, $in, $key) {
                $locked = GigEscrowCharge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== GigEscrowCharge::PAID) {
                    return [409, ['error' => 'not_paid', 'status' => $locked->status]];
                }

                $room = $locked->total_cents - $locked->committedCents();

                if ($in['amount_cents'] > $room) {
                    return [409, ['error' => 'exceeds_refundable', 'refundable_cents' => max(0, $room)]];
                }

                try {
                    return DB::transaction(fn () => GigEscrowMovement::query()->create([
                        'gig_escrow_charge_id' => $locked->id, 'kind' => GigEscrowMovement::REFUND, 'idempotency_key' => $key, 'amount_cents' => $in['amount_cents'],
                        'status' => GigEscrowMovement::PENDING,
                    ]));
                } catch (UniqueConstraintViolationException) {
                    return null;
                }
            });

            if (is_array($created)) {
                return $created;
            }

            if ($created instanceof GigEscrowMovement) {
                return $this->sendRefund($created, $charge);
            }

            $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::REFUND)->where('idempotency_key', $key)->firstOrFail();
        }

        if ($replay->gig_escrow_charge_id !== $charge->id || $replay->amount_cents !== $in['amount_cents']) {
            return [409, ['error' => 'key_conflict']];
        }

        return [200, ['status' => $replay->publicStatus()]];
    }

    /**
     * A platform payout (R-76 P4, e.g. a Dot partner commission): a Paystack transfer from the platform balance to an existing
     * recipient, not tied to a charge. Idempotent on payout_ref: the same ref never makes a second transfer.
     *
     * @param  array{payout_ref: string, recipient_id: int, amount_cents: int, reason: string, description?: ?string}  $in
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function payout(array $in): array
    {
        $ref = strtolower($in['payout_ref']);
        $recipient = GigEscrowRecipient::query()->find($in['recipient_id']);

        if ($recipient === null) {
            return [422, ['error' => 'unknown_recipient']];
        }

        $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::PAYOUT)->where('idempotency_key', $ref)->first();

        if ($replay === null) {
            if (! $recipient->active) {
                return [409, ['error' => 'recipient_inactive']];
            }

            try {
                $created = GigEscrowMovement::query()->create([
                    'kind' => GigEscrowMovement::PAYOUT, 'idempotency_key' => $ref, 'amount_cents' => $in['amount_cents'], 'gig_escrow_recipient_id' => $recipient->id,
                    'reason' => $in['reason'], 'description' => $in['description'] ?? null, 'status' => GigEscrowMovement::PENDING,
                    'paystack_reference' => 'gigpay_'.substr(hash('sha256', $ref), 0, 32),
                ]);

                return $this->sendTransfer($created, null, $recipient);
            } catch (UniqueConstraintViolationException) {
                $replay = GigEscrowMovement::query()->where('kind', GigEscrowMovement::PAYOUT)->where('idempotency_key', $ref)->firstOrFail();
            }
        }

        if ($replay->amount_cents !== $in['amount_cents'] || $replay->gig_escrow_recipient_id !== $recipient->id || $replay->reason !== $in['reason']) {
            return [409, ['error' => 'key_conflict']];
        }

        if ($replay->status === GigEscrowMovement::PENDING && $replay->paystack_code === null) {
            return $this->sendTransfer($replay, null, $recipient); // the first try never got a clear answer
        }

        return [200, ['status' => $replay->publicStatus()]];
    }

    // ---- Paystack calls ----------------------------------------------------------------------

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sendTransfer(GigEscrowMovement $movement, ?GigEscrowCharge $charge, GigEscrowRecipient $recipient): array
    {
        $reference = (string) $movement->paystack_reference;
        $about = $charge !== null ? ['gig_ref' => $charge->gig_ref] : ['payout_ref' => $movement->idempotency_key];
        $reason = $charge !== null ? 'InfoDot gig '.$charge->gig_ref : 'Dot '.str_replace('_', ' ', (string) $movement->reason).' '.$movement->idempotency_key;
        $currency = $charge !== null ? $charge->currency : (string) config('gig_escrow.currency', 'ZAR');
        $pendingWord = $movement->kind === GigEscrowMovement::PAYOUT ? 'sending' : 'releasing';

        try {
            $answer = null;

            if ($movement->failure_reason !== null) {
                // An earlier try may have reached Paystack: ask about our reference before sending again.
                try {
                    $answer = $this->paystack->verifyTransfer($reference);
                } catch (PaystackException $e) {
                    if ($e->httpStatus !== 404) {
                        throw $e;
                    }
                }
            }

            $answer ??= $this->paystack->initiateTransfer($movement->amount_cents, $recipient->recipient_code, $reference, $reason, $currency);
        } catch (PaystackException $e) {
            if ($e->transient || $e->httpStatus === null) {
                $movement->forceFill(['failure_reason' => 'unconfirmed: '.mb_substr($e->getMessage(), 0, 150)])->save();
                Log::warning('Gig escrow transfer could not be confirmed at Paystack; a retry with the same key is safe.', $about + ['kind' => $movement->kind, 'status' => $e->httpStatus]);

                return [503, ['error' => 'provider_unavailable', 'status' => $pendingWord]];
            }

            $this->settle($movement, GigEscrowMovement::FAILED, 'refused: '.mb_substr($e->getMessage(), 0, 150));
            Log::warning('Paystack refused a gig escrow transfer.', $about + ['kind' => $movement->kind, 'status' => $e->httpStatus]);

            return [503, ['error' => 'provider_refused', 'status' => 'failed']];
        }

        $movement->forceFill(['paystack_code' => $answer['transfer_code'], 'failure_reason' => null])->save();

        match ($answer['status']) {
            'success' => $this->settle($movement, GigEscrowMovement::SUCCEEDED),
            'failed', 'abandoned', 'rejected' => $this->settle($movement, GigEscrowMovement::FAILED, 'Paystack transfer '.$answer['status']),
            'reversed' => $this->settle($movement, GigEscrowMovement::REVERSED, 'Paystack transfer reversed'),
            'otp' => $this->flagOtp($movement, $about),
            default => null, // pending / received / queued: the transfer webhook settles it
        };

        return [200, ['status' => $movement->refresh()->publicStatus()]];
    }

    /** @param  array<string, string>  $about */
    private function flagOtp(GigEscrowMovement $movement, array $about): void
    {
        $movement->forceFill(['needs_review' => true, 'failure_reason' => 'Paystack asked for an OTP: disable transfer OTP for API transfers'])->save();
        Log::warning('Paystack wants an OTP for a gig escrow transfer; transfer OTP must be disabled for API transfers.', $about);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sendRefund(GigEscrowMovement $movement, GigEscrowCharge $charge): array
    {
        try {
            $answer = $this->paystack->refund($charge->paystack_reference, $movement->amount_cents);
        } catch (PaystackException $e) {
            if ($e->transient || $e->httpStatus === null) {
                // It may have reached Paystack. Never sent twice: the refund webhook settles it, else a person does.
                $movement->forceFill(['needs_review' => true, 'failure_reason' => 'unconfirmed: '.mb_substr($e->getMessage(), 0, 150)])->save();
                Log::warning('Gig escrow refund could not be confirmed at Paystack; flagged for review.', ['gig_ref' => $charge->gig_ref, 'status' => $e->httpStatus]);

                return [503, ['error' => 'provider_unavailable', 'status' => 'refunding']];
            }

            $this->settle($movement, GigEscrowMovement::FAILED, 'refused: '.mb_substr($e->getMessage(), 0, 150));
            Log::warning('Paystack refused a gig escrow refund.', ['gig_ref' => $charge->gig_ref, 'status' => $e->httpStatus]);

            return [503, ['error' => 'provider_refused', 'status' => 'failed']];
        }

        $movement->forceFill(['paystack_code' => $answer['refund_id']])->save();

        if ($answer['status'] === 'processed') {
            $this->settle($movement, GigEscrowMovement::SUCCEEDED);
        } elseif ($answer['status'] === 'failed') {
            $this->settle($movement, GigEscrowMovement::FAILED, 'Paystack refund failed');
        }

        return [200, ['status' => $movement->refresh()->publicStatus()]];
    }

    /**
     * Move a movement to a final state and queue the event InfoDot is owed. Idempotent: a movement already in that state is left alone.
     * Shared with the webhook processor.
     */
    public function settle(GigEscrowMovement $movement, string $status, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($movement, $status, $reason) {
            $locked = GigEscrowMovement::query()->whereKey($movement->id)->lockForUpdate()->firstOrFail();
            $allowed = match ($status) {
                GigEscrowMovement::SUCCEEDED, GigEscrowMovement::FAILED => $locked->status === GigEscrowMovement::PENDING,
                GigEscrowMovement::REVERSED => in_array($locked->status, [GigEscrowMovement::PENDING, GigEscrowMovement::SUCCEEDED], true),
                default => false,
            };

            if (! $allowed) {
                return false;
            }

            $locked->forceFill(['status' => $status, 'settled_at' => now(), 'failure_reason' => $reason !== null ? mb_substr($reason, 0, 200) : null])->save();
            $type = $locked->kind.'.'.($status === GigEscrowMovement::SUCCEEDED ? 'succeeded' : 'failed');

            if ($locked->kind === GigEscrowMovement::PAYOUT) {
                $this->outbox->emit($type, null, $locked->amount_cents, null, $type.':'.$locked->idempotency_key, $locked->idempotency_key);
            } else {
                $charge = GigEscrowCharge::query()->findOrFail($locked->gig_escrow_charge_id);
                $this->outbox->emit($type, $charge->gig_ref, $locked->amount_cents, $locked->idempotency_key, $type.':'.$locked->idempotency_key);
            }
            $movement->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    private function newReference(): string
    {
        return 'gig_'.bin2hex(random_bytes(12));
    }
}
