<?php

namespace Dot\Connect\Contracts;

use Dot\Connect\Jwt\Pass;

/**
 * Implemented by a platform whose records other platforms hold references to (GET /api/connect/v1/open, always in a
 * person's name): given a reference, say where the person opens it here and what it is called now. Until it is bound
 * the route answers 501.
 */
interface ReferenceOpener
{
    /**
     * @return array{url: string, label: string}|null null when the record is gone or the person may not see it (the caller is told the same either way)
     */
    public function open(string $type, string $uuid, Pass $pass): ?array;
}
