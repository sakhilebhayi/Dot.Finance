<?php

namespace App\Console\Commands\Billing;

use App\Services\Billing\BillingAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Walks the billing audit chain (central billing 2g). Exits non-zero when it is broken, so the watchdog reports it. */
#[Signature('billing:audit-verify')]
#[Description('Check that the billing audit chain is complete and unchanged')]
class VerifyAudit extends Command
{
    public function handle(BillingAudit $audit): int
    {
        $problems = $audit->verify();

        if ($problems === []) {
            $this->info('The billing audit chain is intact.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
