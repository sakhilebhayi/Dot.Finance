<?php

namespace Dot\Connect\Exceptions;

use RuntimeException;

/**
 * Dot.Files answered, and the answer was no: the person may not do this, the document is not there, the content is in
 * a format it does not take, or it moved on since it was read. `reason` is the word Dot.Files gave
 * (not_found, no_access, unsupported_format, invalid_content, too_large, version_conflict, …), safe to branch on.
 */
class DocumentRefused extends RuntimeException
{
    /** @param  array<string, mixed>  $details  what came with the refusal (current_version and checksum on a conflict) */
    public function __construct(public readonly string $reason, public readonly int $status, public readonly array $details = [])
    {
        parent::__construct('Dot.Files refused: '.$reason.'.');
    }
}
