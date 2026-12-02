<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Models\User;
use App\Services\Controls\LedgerRoles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-3 (S-02): InfoDot is the ceiling for who belongs to a company. Before this phase a local owner could add
 * anyone as a member; those rows were never stamped by the sign-in sync, so InfoDot has never confirmed them.
 *
 * Dry run unless --apply. Run it once the people who should keep access have signed in at least once since the
 * release (their sign-in stamps the row); anyone removed here who InfoDot does list comes back at their next sign-in.
 */
#[Signature('finance:teams:prune-unknown {--apply : Remove them (default: only list them)}')]
#[Description('Remove company members InfoDot has never confirmed (local grants made before InfoDot became the ceiling)')]
class PruneUnknownTeamMembers extends Command
{
    public function handle(LedgerRoles $roles): int
    {
        $rows = DB::table('team_user')
            ->join('teams', 'teams.id', '=', 'team_user.team_id')
            ->where('teams.personal_team', false)->whereNotNull('teams.infodot_team_uuid')
            ->whereNull('team_user.infodot_synced_at')
            ->whereColumn('team_user.user_id', '!=', 'teams.user_id')
            ->get(['team_user.team_id', 'team_user.user_id', 'team_user.role']);

        foreach ($rows as $row) {
            $this->line(($this->option('apply') ? 'removing' : 'would remove')." user {$row->user_id} ({$row->role}) from company team {$row->team_id}");

            if (! $this->option('apply')) {
                continue;
            }

            $team = Team::find($row->team_id);
            $user = User::find($row->user_id);

            if ($team === null || $user === null) {
                continue;
            }

            DB::transaction(function () use ($team, $user, $roles) {
                $team->users()->detach($user->id);
                $roles->memberRemoved($team, $user);

                if ($user->current_team_id === $team->id) {
                    $user->forceFill(['current_team_id' => null])->save();
                }
            });
        }

        $this->info($rows->count().' member(s) '.($this->option('apply') ? 'removed.' : 'found. Run with --apply to remove them.'));

        return self::SUCCESS;
    }
}
