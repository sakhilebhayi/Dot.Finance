<?php

namespace Dot\Connect\Http\Controllers;

use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/**
 * Work from InfoDot (contract 0.4), and from 0.5.0 from Dot.Brains. POST /work makes one piece of work for the person the pass names, in the company the
 * pass names; POST /work/status says where earlier work stands. What the work becomes is the platform's own code behind
 * WorkReceiver; a platform that has not built it answers 501.
 */
class WorkController extends Controller
{
    public function create(Request $request): JsonResponse
    {
        if (! app()->bound(WorkReceiver::class)) {
            return $this->answer(['error' => 'not_implemented'], 501);
        }

        $pass = RequirePass::pass($request);

        // Only InfoDot (a process step) and Dot.Brains (an action the person approved there) hand out work, always for a person,
        // and each only under its own sources. Which platforms each may send work to is InfoDot's Connect matrix.
        $sources = WorkOrder::CALLERS[$pass->caller] ?? null;

        if ($sources === null || $pass->personUuid === null || $pass->companyUuid === null) {
            return $this->answer(['error' => 'not_allowed'], 403);
        }

        $data = Validator::make($request->all(), [
            'source' => ['required', 'string', 'regex:'.$sources],
            'title' => ['required', 'string', 'max:255'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'assignee' => ['nullable', 'string', 'max:64'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'checklist' => ['nullable', 'array', 'max:50'],
            'checklist.*' => ['nullable', 'string', 'max:255'],
            'link' => ['nullable', 'url:https,http', 'max:500'],
            'context' => ['nullable', 'string', 'max:255'],
            'kind' => ['nullable', 'string', 'regex:'.WorkOrder::KIND_PATTERN],
        ]);

        if ($data->fails()) {
            return $this->answer(['error' => 'invalid_request', 'fields' => array_keys($data->errors()->toArray())], 422);
        }

        $valid = $data->validated();

        $order = new WorkOrder(
            source: $valid['source'],
            companyUuid: $pass->companyUuid,
            requestedBy: $pass->personUuid,
            title: trim($valid['title']),
            instructions: isset($valid['instructions']) && trim($valid['instructions']) !== '' ? trim($valid['instructions']) : null,
            assigneeUuid: isset($valid['assignee']) && $valid['assignee'] !== '' ? $valid['assignee'] : null,
            dueOn: $valid['due_on'] ?? null,
            checklist: array_values(array_filter(array_map(fn ($item) => trim((string) $item), $valid['checklist'] ?? []), fn (string $item) => $item !== '')),
            link: $valid['link'] ?? null,
            context: $valid['context'] ?? null,
            kind: $valid['kind'] ?? null,
        );

        try {
            $receipt = app(WorkReceiver::class)->create($order, $pass);
        } catch (WorkRefused $e) {
            return $this->answer(['error' => 'refused', 'reason' => $e->reason], 422);
        }

        return $this->answer(['source' => $order->source] + $receipt->toArray(), 201);
    }

    public function status(Request $request): JsonResponse
    {
        if (! app()->bound(WorkReceiver::class)) {
            return $this->answer(['error' => 'not_implemented'], 501);
        }

        $pass = RequirePass::pass($request);

        if ($pass->caller !== 'infodot') {
            return $this->answer(['error' => 'not_allowed'], 403);
        }

        $data = Validator::make($request->all(), [
            'company' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/'],
            'sources' => ['required', 'array', 'min:1', 'max:200'],
            'sources.*' => ['string', 'regex:'.WorkOrder::SOURCE_PATTERN],
        ]);

        if ($data->fails()) {
            return $this->answer(['error' => 'invalid_request'], 422);
        }

        $valid = $data->validated();
        $found = app(WorkReceiver::class)->status($valid['company'], array_values(array_unique($valid['sources'])));

        return $this->answer(['work' => array_map(fn (WorkReceipt $receipt) => $receipt->toArray(), $found)]);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
