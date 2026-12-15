<?php

namespace App\Console\Commands\Billing;

use App\Services\Billing\BillingEventDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Delivers due billing events to platforms (central billing 2f). Exits non-zero when an event gave up, so the watchdog reports it. */
#[Signature('billing:push-events')]
#[Description('Deliver pending billing events to platform webhooks, with retries')]
class PushEvents extends Command
{
    public function handle(BillingEventDelivery $delivery): int
    {
        $counts = $delivery->deliverDue();
        $this->info("sent {$counts['sent']}, retrying {$counts['retrying']}, failed {$counts['failed']}");

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
