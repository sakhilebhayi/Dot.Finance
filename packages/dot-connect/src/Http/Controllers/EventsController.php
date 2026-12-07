<?php

namespace Dot\Connect\Http\Controllers;

use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Hub\Passes;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/connect/v1/events: InfoDot tells this platform about a change to a person or a company. Only InfoDot may
 * call it (a pass in its own name with the events scope). InfoDot sends at least once and may send out of order, so:
 * an id seen before is acknowledged and ignored, and so is a change older than one already applied for the same person
 * and company. Anything else is recorded and handed to the platform's listeners in one transaction; if a listener
 * fails, nothing is recorded and InfoDot tries again.
 */
class EventsController extends Controller
{
    public function __invoke(Request $request, PersonContext $context, Passes $passes): JsonResponse
    {
        abort_unless((bool) config('dotconnect.events'), 404);

        $pass = RequirePass::pass($request);

        if ($pass->caller !== 'infodot' || $pass->isForPerson()) {
            return response()->json(['error' => 'insufficient_scope'], 403);
        }

        $validator = Validator::make($request->json()->all(), [
            'id' => ['required', 'uuid'],
            'type' => ['required', 'string', 'max:60', 'regex:/^[a-z_]+\.[a-z_]+$/'],
            'version' => ['required', 'integer', 'min:1'],
            'sequence' => ['required', 'integer', 'min:1'],
            'company_uuid' => ['nullable', 'string', 'max:64'],
            'person_uuid' => ['nullable', 'string', 'max:64'],
            'occurred_at' => ['required', 'date'],
            'data' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'invalid_event', 'fields' => array_keys($validator->errors()->toArray())], 422);
        }

        $event = $validator->validated();
        $person = $event['person_uuid'] ?? null;
        $company = $event['company_uuid'] ?? null;

        // Whatever this is about, what is held for the person is no longer certain. Cheap, and safe to repeat.
        if ($person !== null) {
            $context->forget($person);
            $passes->forgetPerson($person);
        }

        // One line of history per subject: a person in a company, a company, or a person's active business.
        $stream = explode('.', $event['type'])[0].'|'.($company ?? '').'|'.($person ?? '');

        if (DB::table('dotconnect_events')->where('event_id', $event['id'])->exists()) {
            return response()->json(['status' => 'duplicate']);
        }

        try {
            $status = DB::transaction(function () use ($event, $stream, $person, $company) {
                $stale = DB::table('dotconnect_events')->where('stream', hash('sha256', $stream))->where('sequence', '>', $event['sequence'])->exists();

                DB::table('dotconnect_events')->insert([
                    'event_id' => $event['id'],
                    'type' => $event['type'],
                    'stream' => hash('sha256', $stream),
                    'sequence' => $event['sequence'],
                    'applied' => ! $stale,
                    'received_at' => now(),
                ]);

                if ($stale) {
                    return 'stale';
                }

                event(new ConnectEventReceived($event['id'], $event['type'], $company, $person, (string) $event['occurred_at'], (array) ($event['data'] ?? [])));

                return 'accepted';
            });
        } catch (UniqueConstraintViolationException) {
            // The same event arrived twice at once; the other request has it.
            return response()->json(['status' => 'duplicate']);
        }

        return response()->json(['status' => $status]);
    }
}
