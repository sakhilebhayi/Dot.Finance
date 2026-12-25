<?php

namespace App\Listeners;

use App\Actions\Ecosystem\ApplyMembershipChange;
use App\Models\Team;
use Dot\Connect\Events\ConnectEventReceived;

/**
 * A change InfoDot has just told Dot.Finance about (R-81). What takes access away is applied at once: someone removed
 * from a company (their local finance role, limits and pending asks go with them), a role changed (a local finance
 * role above what InfoDot now allows is dropped), a company closed (everyone but the owner leaves; the books and the
 * link are kept, see ApplyMembershipChange). A company's new name is taken too.
 *
 * What gives access (someone added, a role raised, a new company) needs nothing here: the package has already dropped
 * what it held for the person, so their next page reads InfoDot again and the usual sync applies it.
 */
class ApplyConnectEvent
{
    public function __construct(private ApplyMembershipChange $apply) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (blank($event->companyUuid)) {
            return;
        }

        match ($event->type) {
            ConnectEventReceived::MEMBER_REMOVED => $this->member('member.removed', $event),
            ConnectEventReceived::MEMBER_ROLE_CHANGED => $this->member('member.role_changed', $event),
            ConnectEventReceived::COMPANY_CLOSED => ($this->apply)(['event' => 'team.deleted', 'team_uuid' => (string) $event->companyUuid]),
            ConnectEventReceived::COMPANY_UPDATED => $this->rename($event),
            default => null,
        };
    }

    private function member(string $change, ConnectEventReceived $event): void
    {
        if (blank($event->personUuid)) {
            return;
        }

        ($this->apply)([
            'event' => $change,
            'team_uuid' => (string) $event->companyUuid,
            'person_uuid' => (string) $event->personUuid,
            'role' => is_string($event->data['role'] ?? null) ? $event->data['role'] : null,
            'infodot_role' => is_string($event->data['infodot_role'] ?? null) ? $event->data['infodot_role'] : null,
        ]);
    }

    private function rename(ConnectEventReceived $event): void
    {
        $name = $event->data['name'] ?? null;

        if (! is_string($name) || trim($name) === '') {
            return;
        }

        $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

        if ($team && $team->name !== $name) {
            $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
        }
    }
}
