<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Services\Controls\LedgerRoles;
use App\Support\Ledger\InfoDotRole;
use App\Support\Ledger\Turns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies the companies InfoDot says a person belongs to, on every sign-in.
 *
 * A company here is a team linked to an InfoDot team by uuid. Rules:
 * - Only people InfoDot lists as owner or admin of a company create its team here;
 *   an ordinary member is attached once it exists, so a member can never become
 *   the local owner of someone else's company.
 * - Membership and role follow InfoDot (owner and admin become admin, editor stays
 *   editor or becomes member by the exact role, viewer stays viewer, anything unknown
 *   or empty becomes member: their own claims only; see InfoDotRole).
 * - Companies InfoDot no longer lists for the person are detached, so removing
 *   someone in InfoDot removes their access here at their next sign-in.
 * - The company InfoDot says is active becomes the person's current team.
 * - Personal teams are never linked or removed.
 * - R-50: a company InfoDot marks `entitled: false` for this platform is left exactly as it is here: not created,
 *   not renamed, no membership or role change, and it cannot be the person's current team. A company without
 *   the key (an InfoDot from before R-50) is treated as it always was.
 *
 * A company created here is a company ledger in Dot.Finance: the person's role in it decides
 * what they may do with the books (see LedgerAccess), and removing them in InfoDot removes
 * their access at their next sign-in.
 */
class SyncTeamsFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity  the redeem response
     * @param  bool  $followActive  make the company InfoDot says is active the current team (R-81: false when the same
     *                              rules are applied during a session, where the person stays where they are working)
     */
    public function __invoke(User $user, array $identity, bool $followActive = true): void
    {
        $named = collect($identity['teams'] ?? [])
            ->filter(fn ($t) => is_array($t) && filled($t['uuid'] ?? null) && ! ($t['personal'] ?? false))
            ->keyBy('uuid');

        // Present and anything but exactly true is a refusal; absent is not.
        $refused = $named->filter(fn ($t) => array_key_exists('entitled', $t) && $t['entitled'] !== true);
        $listed = $named->diffKeys($refused);

        // One at a time for each person: the same person can sign in on two screens at once.
        Turns::on($user, function () use ($user, $named, $refused, $listed, $identity, $followActive) {
            foreach ($listed as $uuid => $info) {
                $this->apply($user, (string) $uuid, $info);
                $this->forgetCachedTeams($user);
            }

            // Revocation is about companies InfoDot no longer lists at all; a listed company that does not hold
            // this platform keeps whatever membership it has here.
            $this->revoke($user, $named->keys()->map(fn ($uuid) => (string) $uuid)->all());
            $this->forgetCachedTeams($user);

            $active = $followActive ? ($identity['current_team_uuid'] ?? null) : null;
            $team = $active && $listed->has($active) ? Team::where('infodot_team_uuid', $active)->first() : null;

            if ($team && $user->belongsToTeam($team)) {
                $user->switchTeam($team);
            } else {
                $this->leaveRefusedCompany($user, $refused->keys()->all(), $listed->keys()->all());
            }
        });
    }

    /**
     * A company that does not hold this platform cannot stay the person's current team: move them to an entitled
     * company they belong to here, else to their personal team.
     *
     * @param  list<int|string>  $refused
     * @param  list<int|string>  $entitled
     */
    private function leaveRefusedCompany(User $user, array $refused, array $entitled): void
    {
        $current = $user->current_team_id ? Team::find($user->current_team_id) : null;

        if (! $current || blank($current->infodot_team_uuid) || ! in_array($current->infodot_team_uuid, array_map('strval', $refused), true)) {
            return;
        }

        $next = $user->allTeams()->first(fn ($team) => in_array($team->infodot_team_uuid, array_map('strval', $entitled), true))
            ?? $user->personalTeam();

        if ($next) {
            $user->switchTeam($next);
            $this->forgetCachedTeams($user);
        }
    }

    /** Membership checks read relations cached on the model; reload after changing them. */
    private function forgetCachedTeams(User $user): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info): void
    {
        $role = (string) ($info['role'] ?? '');
        $team = Team::where('infodot_team_uuid', $uuid)->first();

        if (! $team) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            try {
                $team = DB::transaction(fn () => Team::forceCreate([
                    'user_id' => $user->id,
                    'name' => (string) ($info['name'] ?? 'Company'),
                    'personal_team' => false,
                    'infodot_team_uuid' => $uuid,
                ]));
            } catch (UniqueConstraintViolationException) {
                // A colleague signed in at the same moment and made it: this person joins theirs.
                $team = Team::where('infodot_team_uuid', $uuid)->firstOrFail();
            }
        } elseif (filled($info['name'] ?? null) && $team->name !== $info['name']) {
            $team->forceFill(['name' => $info['name']])->save();
        }

        if ($role === 'owner' && $team->user_id !== $user->id) {
            $this->transferOwnership($team, $user);
        }

        if ($team->user_id === $user->id) {
            return; // the local owner needs no membership row
        }

        $localRole = InfoDotRole::here($role, $info['infodot_role'] ?? null, self::roleNow($team, $user));

        if ($user->belongsToTeam($team)) {
            $team->users()->updateExistingPivot($user->id, ['role' => $localRole, 'infodot_synced_at' => now()]);
            // R-44: InfoDot is the ceiling for local finance roles. The sync never raises one; it removes
            // any local grant that is now above what InfoDot allows for this person.
            app(LedgerRoles::class)->reconcile($team, $user);
        } else {
            $team->users()->attach($user->id, ['role' => $localRole, 'infodot_synced_at' => now()]);
        }
    }

    /** The role the person holds in the company here now, read from the membership table; null when they are not in it. */
    public static function roleNow(Team $team, User $user): ?string
    {
        $role = $team->users()->whereKey($user->id)->first()?->getRelationValue('membership')?->getAttribute('role');

        return is_string($role) ? $role : null;
    }

    /**
     * EA-3: InfoDot's owner is the local owner. Whoever signed in first (an admin) created the team here; when the
     * real owner signs in the team moves to them and the earlier holder stays on as an admin, as InfoDot lists them.
     */
    private function transferOwnership(Team $team, User $owner): void
    {
        $previous = (int) $team->user_id;

        $team->users()->detach($owner->id);
        $team->forceFill(['user_id' => $owner->id])->save();

        if ($previous !== $owner->id && ! $team->users()->whereKey($previous)->exists()) {
            $team->users()->attach($previous, ['role' => 'admin', 'infodot_synced_at' => now()]);
        }

        Log::info('Company ownership moved to the owner InfoDot lists.', ['team_id' => $team->id, 'from_user_id' => $previous, 'to_user_id' => $owner->id]);
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->allTeams()->filter(fn ($team) => filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $keep, true));

        foreach ($stale as $team) {
            if ($team->user_id === $user->id) {
                // Cannot detach a team's owner; surface it instead of leaving it silent.
                Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);

                continue;
            }

            $team->users()->detach($user->id);
            app(LedgerRoles::class)->memberRemoved($team, $user); // R-44: their local role, limits and pending asks go with them

            if ($user->current_team_id === $team->id) {
                $user->forceFill(['current_team_id' => null])->save();
            }
        }
    }
}
