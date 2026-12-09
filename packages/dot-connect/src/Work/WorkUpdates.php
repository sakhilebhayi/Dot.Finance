<?php

namespace Dot\Connect\Work;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;

/**
 * Tells InfoDot that work it asked for has changed (started, done, cancelled, or opened again), so the step in InfoDot
 * follows without anyone ticking it twice. Best effort: a report that does not arrive is caught up by InfoDot, which
 * asks every platform where its open work stands (POST /api/connect/v1/work/status). So the platform needs no retry
 * queue of its own; call this after the response (`defer()`), never inside a transaction.
 */
class WorkUpdates
{
    public function __construct(private Hub $hub) {}

    /** @throws ConnectUnavailable when InfoDot cannot be reached or refuses the report */
    public function report(string $source, WorkReceipt $receipt): void
    {
        if (! Connect::enabled() || preg_match(WorkOrder::SOURCE_PATTERN, $source) !== 1) {
            return;
        }

        try {
            $response = $this->hub->request()->post('/work-updates', ['source' => $source] + $receipt->toArray());
        } catch (ConnectUnavailable $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached with a work update.');
        }

        if (! $response->successful()) {
            throw new ConnectUnavailable('refused', 'InfoDot refused a work update ('.$response->status().').');
        }
    }

    /** As report(), but never throws: for a model event, where the work itself must not fail because InfoDot is away. */
    public function tryReport(string $source, WorkReceipt $receipt): bool
    {
        try {
            $this->report($source, $receipt);

            return true;
        } catch (ConnectUnavailable) {
            return false;
        }
    }
}
