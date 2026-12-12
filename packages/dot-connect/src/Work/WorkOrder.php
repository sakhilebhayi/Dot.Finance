<?php

namespace Dot\Connect\Work;

/**
 * One piece of work InfoDot (or, from 0.5.0, Dot.Brains) asks a platform to make (contract 0.4). The source names where it came from in InfoDot
 * (`infodot:process-step:<uuid>`), and is what makes asking twice safe. People are named by their InfoDot uuid.
 *
 * `kind` (0.4.1) says which of the platform's own records the work is, for a platform that makes more than one sort (Dot.HR:
 * `onboarding` or `offboarding`). A platform that makes one sort ignores it.
 */
final class WorkOrder
{
    /** @param  list<string>  $checklist */
    public function __construct(
        public readonly string $source,
        public readonly string $companyUuid,
        public readonly string $requestedBy,
        public readonly string $title,
        public readonly ?string $instructions,
        public readonly ?string $assigneeUuid,
        public readonly ?string $dueOn,
        public readonly array $checklist,
        public readonly ?string $link,
        public readonly ?string $context,
        public readonly ?string $kind = null,
    ) {}

    /** The pattern every source from InfoDot follows. Only these are reported back to InfoDot (WorkUpdates). */
    public const SOURCE_PATTERN = '/^infodot:[a-z-]{1,40}:[A-Za-z0-9-]{1,64}$/';

    /**
     * 0.5.0: Dot.Brains may hand out work too, for the person who approved it there. Its sources name the approved action
     * (`brain:action:<uuid>`) and are never reported to InfoDot, which did not ask for them.
     */
    public const BRAIN_SOURCE_PATTERN = '/^brain:action:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** Who may hand out work, and the sources each may use: one caller can never name another's work. */
    public const CALLERS = ['infodot' => self::SOURCE_PATTERN, 'brain' => self::BRAIN_SOURCE_PATTERN];

    /** The pattern a kind follows. */
    public const KIND_PATTERN = '/^[a-z][a-z_-]{0,31}$/';
}
