<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingAccount;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\BillingApi;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/billing/v1/accounts finds or makes the billing account of an InfoDot company and links the calling platform to it.
 * GET /api/billing/v1/accounts/{id} reads one, for a linked platform only; any other account reads as not found.
 */
class AccountController extends Controller
{
    public function store(Request $request, BillingAccounts $accounts): JsonResponse
    {
        try {
            $account = $accounts->findOrCreate(BillingApi::platform($request), $request->only(['company_uuid', 'name', 'billing_email', 'vat_number']));
        } catch (DomainException $e) {
            return BillingApi::error($e->getMessage(), match ($e->getMessage()) {
                'company_uuid_invalid' => 'company_uuid is the InfoDot company uuid.',
                'name_invalid' => 'name is required, up to 120 characters.',
                'billing_email_invalid' => 'billing_email is not an email address.',
                default => 'vat_number is ten digits starting with 4.',
            }, 422);
        }

        return response()->json(['account' => $account->toApi()], $account->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $account = BillingAccount::query()->where('uuid', strtolower($id))->first();

        if ($account === null || ! $account->isLinkedTo(BillingApi::platform($request))) {
            return BillingApi::error('account_not_found', 'No account with that id is linked to this platform.', 404);
        }

        return response()->json(['account' => $account->toApi()]);
    }
}
