<?php

namespace App\Support\Ledger;

/**
 * InfoDot's company role as this app's team role: one definition for the sign-in sync and the membership events.
 *
 * InfoDot sends two words: `role`, which older platforms understand and which says "editor" for a manager and a member alike, and
 * `infodot_role`, the exact one. The exact one decides when it is there: a manager is an editor here, a member is a member (their own
 * claims only). It can lower what `role` says, never raise it. Without it, `role` decides as before.
 * An answer without the exact role cannot tell a manager from a member, so it never turns someone already a member here into an editor.
 * A role this app has never heard of, or none at all, gets the least: their own claims.
 */
final class InfoDotRole
{
    public static function here(string $role, mixed $exact = null, ?string $current = null): string
    {
        return match (true) {
            in_array($role, ['owner', 'admin'], true) => 'admin',
            $role === 'editor' && $current === 'member' && in_array($exact, [null, ''], true) => 'member',
            $role === 'editor' => in_array($exact, [null, '', 'manager'], true) ? 'editor' : 'member',
            $role === 'viewer' => 'viewer',
            default => 'member',
        };
    }
}
