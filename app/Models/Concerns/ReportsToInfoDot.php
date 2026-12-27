<?php

namespace App\Models\Concerns;

use App\Models\InfoDotWork;

/**
 * A document that can be asked for by an InfoDot process step (an expense claim, a sales invoice, a supplier bill, a purchase request):
 * when its status changes, the step in InfoDot is told, so approving, issuing, paying or ordering it closes the step there.
 */
trait ReportsToInfoDot
{
    protected static function bootReportsToInfoDot(): void
    {
        static::updated(fn ($document) => $document->wasChanged('status') ? InfoDotWork::reportFor($document) : null);
    }
}
