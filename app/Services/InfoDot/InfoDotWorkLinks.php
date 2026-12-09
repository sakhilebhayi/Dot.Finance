<?php

namespace App\Services\InfoDot;

use App\Models\InfoDotWork;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Ties a document saved here to the InfoDot process step that asked for it. The step's link opens the form with the
 * request's uuid; the form carries it back on save, and the first document saved from it answers the step. Only in the
 * business's own ledger, only while nothing answers the step yet, and only for someone who may make that document here.
 */
class InfoDotWorkLinks
{
    /** The open request this person may answer from the form they are on, or null. */
    public function pending(mixed $uuid, string $kind, ?User $user): ?InfoDotWork
    {
        if (! is_string($uuid) || ! Str::isUuid($uuid) || $user === null || ! array_key_exists($kind, InfoDotWork::KINDS)) {
            return null;
        }

        $work = InfoDotWork::where('uuid', $uuid)->where('kind', $kind)->first();
        $context = LedgerContext::current();

        if ($work === null || $context === null || ! $context->isCompany() || $context->teamId !== $work->team_id || $work->document() !== null) {
            return null;
        }

        return (LedgerAccess::for($user, $context)?->can(InfoDotWork::KINDS[$kind]['capability']) ?? false) ? $work : null;
    }

    /** After a document is saved from a step's link: tie it to the step, and tell InfoDot it has started. */
    public function attach(Request $request, Model $document): void
    {
        $kind = InfoDotWork::kindOf($document);
        $user = $request->user();
        $work = $kind !== null ? $this->pending($request->input('infodot_work'), $kind, $user instanceof User ? $user : null) : null;

        if ($work === null) {
            return;
        }

        // Only if nothing answered the step in the meantime: the first document saved from the link stands.
        $tied = InfoDotWork::whereKey($work->id)
            ->where(fn ($q) => $work->document_id === null ? $q->whereNull('document_id') : $q->where('document_id', $work->document_id))
            ->update(['document_id' => $document->getKey(), 'updated_at' => now()]);

        if ($tied === 1) {
            InfoDotWork::reportFor($document);
        }
    }
}
