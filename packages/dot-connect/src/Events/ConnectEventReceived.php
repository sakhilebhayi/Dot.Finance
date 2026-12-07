<?php

namespace Dot\Connect\Events;

/**
 * Something changed in InfoDot that this platform should know: someone joined or left a company, a role changed, a
 * company was created, changed or closed, a person switched the business they are working in. The platform listens for
 * this and updates its own records. A listener that throws makes InfoDot send the change again later; a change is
 * handed over once (a repeat, or one older than what is already known for the same person and company, never arrives).
 */
final class ConnectEventReceived
{
    public const MEMBER_ADDED = 'member.added';

    public const MEMBER_REMOVED = 'member.removed';

    public const MEMBER_ROLE_CHANGED = 'member.role_changed';

    public const COMPANY_CREATED = 'company.created';

    public const COMPANY_UPDATED = 'company.updated';

    public const COMPANY_CLOSED = 'company.closed';

    public const ACTIVE_BUSINESS_CHANGED = 'person.active_business_changed';

    /** @param  array<string, mixed>  $data */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly ?string $companyUuid,
        public readonly ?string $personUuid,
        public readonly string $occurredAt,
        public readonly array $data,
    ) {}
}
