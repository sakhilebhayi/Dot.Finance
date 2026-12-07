<?php

namespace App\Services\Integrations\Sheet;

use RuntimeException;

/** Dot.Sheet could not give what was asked for. The message is written for the person and safe to show. */
class SheetRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 503)
    {
        parent::__construct($message);
    }
}
