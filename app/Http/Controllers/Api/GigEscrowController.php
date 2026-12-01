<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GigEscrow\GigEscrow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * InfoDot -> Finance gig escrow API (R-76 contract). Every route sits behind VerifyGigEscrowCall (switch, size, signature).
 * Errors: 401 bad signature, 404 unknown gig_ref, 409 wrong state, 422 invalid, 503 not configured or Paystack down.
 * Bodies are read from the signed raw content only, and a validation answer names fields, never their values.
 */
class GigEscrowController extends Controller
{
    public function __construct(private readonly GigEscrow $escrow) {}

    public function banks(): JsonResponse
    {
        return $this->answer($this->escrow->banks());
    }

    public function recipients(Request $request): JsonResponse
    {
        $body = $this->body($request);

        if (is_string($body['account_number'] ?? null)) {
            $body['account_number'] = preg_replace('/[\s-]+/', '', $body['account_number']);
        }

        $valid = Validator::make($body, [
            'earner_ref' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            'bank_code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'account_number' => ['required', 'string', 'regex:/^\d{6,20}$/'],
        ]);

        if ($valid->fails()) {
            return $this->invalid($valid->errors()->keys());
        }

        return $this->answer($this->escrow->recipient($valid->validated()));
    }

    public function charge(Request $request): JsonResponse
    {
        $valid = Validator::make($this->body($request), [
            'gig_ref' => ['required', 'uuid'],
            'business_ref' => ['required', 'uuid'],
            'payer_email' => ['required', 'email', 'max:200'],
            'price_cents' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'fee_cents' => ['required', 'integer', 'min:0', 'max:2000000000'],
            'total_cents' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'currency' => ['required', 'string', 'in:'.config('gig_escrow.currency', 'ZAR')],
            'description' => ['nullable', 'string', 'max:140'],
            'return_url' => ['nullable', 'url:https', 'max:500'],
        ]);

        if ($valid->fails()) {
            return $this->invalid($valid->errors()->keys());
        }

        $in = $valid->validated();

        if ($in['total_cents'] !== $in['price_cents'] + $in['fee_cents']) {
            return response()->json(['error' => 'total_mismatch'], 422);
        }

        return $this->answer($this->escrow->charge($in + ['description' => null, 'return_url' => null]));
    }

    public function release(Request $request, string $gigRef): JsonResponse
    {
        $valid = Validator::make($this->body($request), [
            'recipient_id' => ['required', 'integer', 'min:1'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'release_key' => ['required', 'uuid'],
        ]);

        if ($valid->fails()) {
            return $this->invalid($valid->errors()->keys());
        }

        return $this->answer($this->escrow->release($gigRef, $valid->validated()));
    }

    public function refund(Request $request, string $gigRef): JsonResponse
    {
        $valid = Validator::make($this->body($request), [
            'amount_cents' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'refund_key' => ['required', 'uuid'],
        ]);

        if ($valid->fails()) {
            return $this->invalid($valid->errors()->keys());
        }

        return $this->answer($this->escrow->refund($gigRef, $valid->validated()));
    }

    public function payout(Request $request): JsonResponse
    {
        $valid = Validator::make($this->body($request), [
            'payout_ref' => ['required', 'uuid'],
            'recipient_id' => ['required', 'integer', 'min:1'],
            'amount_cents' => ['required', 'integer', 'min:100', 'max:10000000'],
            'reason' => ['required', 'string', 'in:partner_commission'],
            'description' => ['nullable', 'string', 'max:140'],
        ]);

        if ($valid->fails()) {
            return $this->invalid($valid->errors()->keys());
        }

        return $this->answer($this->escrow->payout($valid->validated()));
    }

    public function cancel(string $gigRef): JsonResponse
    {
        return $this->answer($this->escrow->cancel($gigRef));
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    /** @param  list<string>  $fields */
    private function invalid(array $fields): JsonResponse
    {
        return response()->json(['error' => 'invalid_request', 'errors' => $fields], 422);
    }

    /** @param  array{0: int, 1: array<string, mixed>}  $result */
    private function answer(array $result): JsonResponse
    {
        return response()->json($result[1], $result[0]);
    }
}
