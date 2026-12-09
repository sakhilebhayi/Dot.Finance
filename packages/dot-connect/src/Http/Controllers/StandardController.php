<?php

namespace Dot\Connect\Http\Controllers;

use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Support\Connect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The routes every platform answers the same way, so no pair of platforms needs its own integration:
 * health (is Connect on here, and what does it offer), summary, records and open. What a platform actually returns is
 * its own code behind three small contracts; one that is not offered answers 501.
 */
class StandardController extends Controller
{
    public function health(Request $request): JsonResponse
    {
        RequirePass::pass($request);

        return $this->answer([
            'platform' => Connect::platform(),
            'contract' => Connect::CONTRACT,
            'package' => Connect::version(),
            'events' => (bool) config('dotconnect.events'),
            'offers' => [
                'summary' => app()->bound(SummaryProvider::class),
                'records' => app()->bound(RecordsProvider::class),
                'open' => app()->bound(ReferenceOpener::class),
                'work' => app()->bound(WorkReceiver::class),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        if (! app()->bound(SummaryProvider::class)) {
            return $this->answer(['error' => 'not_implemented'], 501);
        }

        $pass = RequirePass::pass($request);
        $company = $this->company($request, $pass);

        if ($company === null) {
            return $this->answer(['error' => 'invalid_company'], 400);
        }

        $summary = app(SummaryProvider::class)->summary($company, $pass);

        return $summary === null ? $this->answer(['error' => 'not_found'], 404) : $this->answer(['company_uuid' => $company, 'summary' => $summary]);
    }

    public function records(Request $request): JsonResponse
    {
        if (! app()->bound(RecordsProvider::class)) {
            return $this->answer(['error' => 'not_implemented'], 501);
        }

        $pass = RequirePass::pass($request);
        $company = $this->company($request, $pass);
        $type = (string) $request->query('type');

        if ($company === null || preg_match('/^[a-z_]{1,40}$/', $type) !== 1) {
            return $this->answer(['error' => $company === null ? 'invalid_company' : 'invalid_type'], 400);
        }

        $records = app(RecordsProvider::class)->records($company, [
            'type' => $type,
            'search' => mb_substr(trim((string) $request->query('search')), 0, 100),
            'limit' => max(1, min(50, (int) $request->query('limit', 20))),
        ], $pass);

        return $records === null ? $this->answer(['error' => 'invalid_type'], 400) : $this->answer(['company_uuid' => $company, 'records' => $records]);
    }

    public function open(Request $request): JsonResponse
    {
        if (! app()->bound(ReferenceOpener::class)) {
            return $this->answer(['error' => 'not_implemented'], 501);
        }

        $pass = RequirePass::pass($request);
        $type = (string) $request->query('type');
        $uuid = (string) $request->query('uuid');

        if (preg_match('/^[a-z_]{1,40}$/', $type) !== 1 || preg_match('/^[A-Za-z0-9-]{1,64}$/', $uuid) !== 1) {
            return $this->answer(['error' => 'invalid_reference'], 400);
        }

        $found = app(ReferenceOpener::class)->open($type, $uuid, $pass);

        return $found === null ? $this->answer(['error' => 'not_found'], 404) : $this->answer(['url' => (string) $found['url'], 'label' => (string) $found['label']]);
    }

    /** The company the request is about: the one in the pass for a person, the `company` parameter for a platform acting as itself. */
    private function company(Request $request, Pass $pass): ?string
    {
        $asked = (string) $request->query('company');

        if ($pass->isForPerson()) {
            return $asked === '' || $asked === $pass->companyUuid ? $pass->companyUuid : null;
        }

        return preg_match('/^[A-Za-z0-9-]{1,64}$/', $asked) === 1 ? $asked : null;
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
