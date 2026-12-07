<?php

namespace Dot\Connect\Jwt;

/**
 * A verified pass: who is calling, what for, and (when a platform acts for someone) which person in which company.
 * A scope is a ceiling. For a person, the receiving platform still applies that person's own permissions.
 */
final class Pass
{
    public const SERVICE = 'service';

    public const ON_BEHALF = 'on_behalf';

    /** @param  list<string>  $scopes */
    public function __construct(
        public readonly string $caller,
        public readonly string $use,
        public readonly array $scopes,
        public readonly ?string $personUuid,
        public readonly ?string $companyUuid,
        public readonly ?string $role,
        public readonly ?string $infodotRole,
        public readonly string $id,
        public readonly int $expiresAt,
    ) {}

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isForPerson(): bool
    {
        return $this->use === self::ON_BEHALF;
    }
}
