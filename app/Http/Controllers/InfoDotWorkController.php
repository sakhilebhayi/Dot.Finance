<?php

namespace App\Http\Controllers;

use App\Models\InfoDotWork;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContextManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link on an InfoDot process step done here: it opens the business's ledger and then the document the step asked
 * for, or the form to make it when there is none yet. Someone outside the business gets a 404.
 */
class InfoDotWorkController extends Controller
{
    public function open(Request $request, string $work, LedgerContextManager $contexts): RedirectResponse
    {
        $found = InfoDotWork::where('uuid', $work)->first();
        $context = $found !== null ? $contexts->resolve($request->user(), $found->team_id) : null;

        abort_if($found === null || $context === null, 404);
        abort_if(LedgerAccess::for($request->user(), $context)?->ownClaimsOnly() === true && ! $found->isOpenTo($request->user()), 404);

        $contexts->remember($context);
        $document = $found->document();
        $spec = InfoDotWork::KINDS[$found->kind];

        if ($document !== null) {
            return redirect()->route($spec['show'], $document->getKey());
        }

        return redirect()->route($spec['create'], ['infodot_work' => $found->uuid])
            ->with('status', 'Now working in '.$context->label().'. The InfoDot process step "'.$found->title.'" asks for '.$spec['words'].': save it here and the step follows it.');
    }
}
