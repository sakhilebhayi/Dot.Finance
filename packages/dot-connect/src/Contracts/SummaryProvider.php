<?php

namespace Dot\Connect\Contracts;

use Dot\Connect\Jwt\Pass;

/**
 * Implemented by a platform that lets others read approved summary figures for a company (GET /api/connect/v1/summary,
 * scope `summary.read`). Bind it in a service provider; until then the route answers 501.
 */
interface SummaryProvider
{
    /**
     * Totals and counts only, never a record. For a pass in a person's name, apply that person's own permissions.
     *
     * @return array<string, mixed>|null null when this platform holds nothing for the company
     */
    public function summary(string $companyUuid, Pass $pass): ?array;
}
