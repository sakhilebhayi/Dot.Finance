<?php

namespace App\Jobs;

use App\Mail\PurchaseOrderMail;
use App\Models\Purchases\PurchaseOrder;
use App\Services\Purchases\PurchaseOrderRenderer;
use App\Support\Ledger\LedgerContext;
use App\Support\OutgoingMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails one purchase order to its supplier, off the request. The order was marked "asked for" before this was queued; this marks it handed
 * to the mail system, or failed once the retries are used up (in plain words, never the server's). An order that was cancelled or closed
 * while the email waited is not sent.
 */
class SendPurchaseOrder implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function __construct(public int $orderId, public ?int $userId, public ?int $teamId, public ?string $message)
    {
        $this->afterCommit();
    }

    public function handle(PurchaseOrderRenderer $renderer): void
    {
        LedgerContext::run(LedgerContext::fromOwner($this->userId, $this->teamId), function () use ($renderer): void {
            $order = PurchaseOrder::query()->find($this->orderId);
            if ($order === null || $order->sent_to === null || $order->sent_at !== null) {
                return;
            }
            if ($order->status !== 'ordered' || ! PurchaseOrder::enabled()) {
                $order->fill(['send_error' => 'It was not sent: the order was no longer open.'])->save();

                return;
            }

            if (! OutgoingMail::isOn()) {
                $order->fill(['send_error' => 'Email was switched off before it could be sent. Nothing was sent.'])->save();

                return;
            }

            Mail::to($order->sent_to)->send(new PurchaseOrderMail($order, $renderer->businessName($order), $this->message, $renderer->pdf($order), $renderer->filename($order), $renderer->replyAddress($order)));
            $order->fill(['sent_at' => now()])->save();
        });
    }

    public function failed(Throwable $e): void
    {
        LedgerContext::run(LedgerContext::fromOwner($this->userId, $this->teamId), function (): void {
            $order = PurchaseOrder::query()->find($this->orderId);
            if ($order !== null && $order->sent_at === null) {
                $order->fill(['send_error' => 'The email could not be handed to the mail system. Nothing was sent.'])->save();
            }
        });
    }
}
