<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and hands it to the same sync the older sign-in uses, so there is one set of
 * rules for creating a company's team, following a role and removing someone InfoDot no longer lists. The sync runs
 * only when the answer differs from the one applied last, so an ordinary page load costs one cache read.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no answer under fifteen minutes old is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = 'dotconnect:applied:'.$user->getKey();

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, $atSignIn);

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        $personal = collect($identity['teams'])->first(fn (array $team) => $team['personal'] === true);

        if (request()->hasSession()) {
            $personal === null
                ? request()->session()->forget(EnsureCompanyEntitled::PERSONAL)
                : request()->session()->put(EnsureCompanyEntitled::PERSONAL, $personal['entitled'] === true);
        }

        Cache::put($key, $fingerprint, 86400);

        return self::APPLIED;
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Finance.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array<string, mixed>>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'infodot_role' => is_string($company['infodot_role'] ?? null) ? $company['infodot_role'] : null,
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
