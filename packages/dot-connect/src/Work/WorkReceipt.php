<?php

namespace Dot\Connect\Work;

/**
 * Where one piece of work stands on the platform that holds it. `ref` is the platform's own id for the record, `url` the
 * address that opens it there (the platform checks the person's permission when they arrive).
 */
final class WorkReceipt
{
    public const OPEN = 'open';

    public const STARTED = 'started';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::OPEN, self::STARTED, self::DONE, self::CANCELLED];

    public function __construct(
        public readonly string $ref,
        public readonly string $status,
        public readonly ?string $url = null,
        public readonly ?string $doneByUuid = null,
        public readonly ?string $doneAt = null,
    ) {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown work status: '.$status);
        }
    }

    /** @return array{ref: string, status: string, url: ?string, done_by: ?string, done_at: ?string} */
    public function toArray(): array
    {
        return ['ref' => $this->ref, 'status' => $this->status, 'url' => $this->url, 'done_by' => $this->doneByUuid, 'done_at' => $this->doneAt];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): ?self
    {
        $ref = $data['ref'] ?? null;
        $status = $data['status'] ?? null;

        if (! is_string($ref) || $ref === '' || ! in_array($status, self::STATUSES, true)) {
            return null;
        }

        $text = fn (string $key) => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self($ref, $status, $text('url'), $text('done_by'), $text('done_at'));
    }
}
