<?php

namespace Dot\Connect\Work;

use RuntimeException;

/**
 * The platform will not make this work. `reason` is a short code InfoDot shows in plain words: `not_allowed` (the person
 * may not create work here), `company_not_here` (the company does not use this platform), `assignee_not_in_company`,
 * and from 0.4.1 `assignee_needed` (the work is about a person and none was named), `not_on_record` (the person has no
 * record of the sort the work needs here, such as an employee record), `kind_unknown` (the kind is missing or not one
 * this platform makes), and from 0.4.2 `assignee_not_allowed` (the person the work is given to may not make that record
 * here).
 */
final class WorkRefused extends RuntimeException
{
    public const NOT_ALLOWED = 'not_allowed';

    public const COMPANY_NOT_HERE = 'company_not_here';

    public const ASSIGNEE_NOT_IN_COMPANY = 'assignee_not_in_company';

    public const ASSIGNEE_NEEDED = 'assignee_needed';

    public const NOT_ON_RECORD = 'not_on_record';

    public const KIND_UNKNOWN = 'kind_unknown';

    public const ASSIGNEE_NOT_ALLOWED = 'assignee_not_allowed';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
