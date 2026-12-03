<?php

namespace App\Console\Commands\Tax;

use App\Services\Tax\TaxRuleWatch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** EA-8 (M-06): lists the tax rules and rates whose validity ends soon (or has ended) with nothing taking over. Read-only; exits 1 when there are any. */
#[Signature('finance:tax:rules-watch {--days=120 : How far ahead counts as "ending soon"}')]
#[Description('List tax rules and rates that end soon with no successor')]
class RulesWatch extends Command
{
    public function handle(TaxRuleWatch $watch): int
    {
        $rows = $watch->expiring(null, max(1, (int) $this->option('days')));

        if ($rows === []) {
            $this->info('Every tax rule and rate in use is valid beyond the window or has a successor.');

            return self::SUCCESS;
        }

        foreach ($rows as $r) {
            $this->warn(sprintf('%-5s %-34s %-6s valid to %s (%s days): %s', $r['kind'], $r['key'], $r['qualifier'], $r['valid_to'], $r['days_left'], $r['state']));
        }

        return self::FAILURE;
    }
}
