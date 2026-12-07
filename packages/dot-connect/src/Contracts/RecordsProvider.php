<?php

namespace Dot\Connect\Contracts;

use Dot\Connect\Jwt\Pass;

/**
 * Implemented by a platform that lets a person, working in another platform, pick from its records
 * (GET /api/connect/v1/records, scope `records.read`, always in a person's name). The other platform keeps a reference
 * (uuid, label, when read), never a copy of the record. Until it is bound the route answers 501.
 */
interface RecordsProvider
{
    /**
     * @param  array{type: string, search: string, limit: int}  $query
     * @return list<array{uuid: string, type: string, label: string}>|null null when the type is not one this platform offers
     */
    public function records(string $companyUuid, array $query, Pass $pass): ?array;
}
