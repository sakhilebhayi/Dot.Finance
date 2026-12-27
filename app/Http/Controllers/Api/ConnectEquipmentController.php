<?php

namespace App\Http\Controllers\Api;

use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Services\Purchases\DeliveredEquipment;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Dot\Connect\Http\Middleware\RequirePass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Equipment that arrived on an order, read by Dot.Assets for the person adding it to the asset register. Needs a pass InfoDot issued in that
 * person's name, and answers only what they could read here: a person who may not see the books is told no more than that the record is not
 * found. Reading changes nothing.
 */
class ConnectEquipmentController extends Controller
{
    public function __invoke(Request $request, string $uuid, DeliveredEquipment $equipment): JsonResponse
    {
        abort_unless(DeliveredEquipment::enabled(), 404);

        $pass = RequirePass::pass($request);
        abort_unless($pass->caller === DeliveredEquipment::PLATFORM, 403);

        $team = Team::where('infodot_team_uuid', $pass->companyUuid)->where('personal_team', false)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();
        $found = null;

        if ($team !== null && $person !== null) {
            $context = LedgerContext::company($team);
            $found = (LedgerAccess::for($person, $context)?->can(Capability::ViewFinance) ?? false) ? $equipment->find($context, $uuid) : null;
        }

        if ($found === null) {
            return response()->json(['error' => 'not_found'], 404, ['Cache-Control' => 'no-store']);
        }

        Log::info('Dot Connect: delivered equipment was read for a person by Dot.Assets.', ['team_id' => $team->id, 'user_id' => $person->id]);

        return response()->json(['company_uuid' => $pass->companyUuid, 'equipment' => $found], 200, ['Cache-Control' => 'no-store']);
    }
}
