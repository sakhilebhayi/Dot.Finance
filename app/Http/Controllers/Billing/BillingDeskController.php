<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingAuditEntry;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingRefund;
use App\Models\Billing\BillingSubscription;
use App\Models\User;
use App\Services\Billing\BillingAudit;
use App\Services\Billing\BillingRefunds;
use App\Services\Billing\PriceBook;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The billing desk (central billing 2g): what is waiting for a Finance operator across the ecosystem's billing, what needs a
 * second look, and the audit chain. Only billing.admin reaches it (routes); refunds also need billing.refund. Three decisions
 * only: approve a product, approve or reject a price, approve or reject a refund. Every decision is made by a service, which
 * writes the audit row.
 */
class BillingDeskController extends Controller
{
    private const TABS = ['waiting', 'review', 'audit'];

    public function index(Request $request, BillingRefunds $refunds, BillingAudit $audit): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'waiting';

        $waitingRefunds = BillingRefund::query()->with(['payment.subscription.account'])->where('status', BillingRefund::REQUESTED)->oldest('id')->get();
        $proposals = BillingPrice::query()->with('product.platform')->where('status', 'proposed')->oldest('id')->get();
        $products = BillingProduct::query()->with('platform')->where('status', BillingProduct::PENDING)->orderBy('code')->get();
        $review = BillingSubscription::query()->with(['account', 'platform'])->where('needs_review', true)->latest('updated_at')->limit(100)->get();

        $data = compact('tab', 'waitingRefunds', 'proposals', 'products', 'review') + [
            'waitingCount' => $waitingRefunds->count() + $proposals->count() + $products->count(),
            'refundable' => $waitingRefunds->mapWithKeys(fn (BillingRefund $r) => [$r->id => $refunds->refundable($r->payment) + $r->amount_cents]),
            'mayRefund' => $request->user()->can('billing.refund'),
            'platforms' => BillingPlatform::query()->pluck('name', 'id'),
        ];

        if ($tab === 'audit') {
            $rows = BillingAuditEntry::query()->orderByDesc('sequence')->limit(100)->get()->filter(fn ($r) => $r instanceof BillingAuditEntry);
            $userIds = $rows->map(fn (BillingAuditEntry $r) => str_starts_with($r->actor, 'user:') ? (int) substr($r->actor, 5) : null)->filter()->unique();
            $data += [
                'auditRows' => $rows,
                'auditTotal' => BillingAuditEntry::query()->count(),
                'auditProblems' => $audit->verify(),
                'people' => User::query()->whereIn('id', $userIds)->pluck('name', 'id'),
            ];
        }

        return view('billing.desk', $data);
    }

    public function approveProduct(Request $request, BillingProduct $product, PriceBook $book): RedirectResponse
    {
        return $this->attempt(fn () => $book->approveProduct($product, BillingAudit::user($request->user())), "{$product->code} is approved and can be priced.");
    }

    public function approvePrice(Request $request, BillingPrice $price, PriceBook $book): RedirectResponse
    {
        return $this->attempt(fn () => $book->approve($price, (string) $request->user()->name, BillingAudit::user($request->user())), 'The price is approved.');
    }

    public function rejectPrice(Request $request, BillingPrice $price, PriceBook $book): RedirectResponse
    {
        return $this->attempt(fn () => $book->reject($price, (string) $request->user()->name, BillingAudit::user($request->user())), 'The proposal is rejected.');
    }

    public function approveRefund(Request $request, BillingRefund $refund, BillingRefunds $refunds): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        return $this->attempt(fn () => $refunds->approve($refund, $request->user(), $data['note'] ?? null), 'Paystack has the refund. The payment changes when Paystack confirms it.');
    }

    public function rejectRefund(Request $request, BillingRefund $refund, BillingRefunds $refunds): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        return $this->attempt(fn () => $refunds->reject($refund, $request->user(), $data['note']), 'The refund is rejected. The platform is told your reason.');
    }

    private function attempt(callable $do, string $done): RedirectResponse
    {
        try {
            $do();
        } catch (DomainException $e) {
            return back()->withErrors(['billing' => self::explain($e->getMessage())]);
        }

        return back()->with('status', $done);
    }

    private static function explain(string $code): string
    {
        return match ($code) {
            'product_not_pending' => 'That product was already decided.',
            'product_not_approved' => 'Approve the product before its price.',
            'price_not_proposed' => 'That proposal was already decided.',
            'price_overlaps_scheduled_version' => 'A later version of this price is already scheduled. Reject this one or the later one first.',
            'refund_not_requested' => 'That refund was already decided.',
            'amount_invalid' => 'The payment no longer has that much left to refund.',
            'payments_unavailable' => 'Finance is not taking payments right now, so it cannot ask Paystack for a refund.',
            'paystack_refused' => 'Paystack did not accept the refund. It is back in the list to try again.',
            'note_required' => 'Say why you are rejecting it.',
            default => 'That could not be done.',
        };
    }
}
