<?php

namespace Dot\Connect\Hub;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * This platform talking to InfoDot, server to server: it names itself and proves it with the secret the two already
 * share. The secret goes to the configured InfoDot address only, over https, and nowhere else.
 */
class Hub
{
    public function request(): PendingRequest
    {
        $secret = (string) config('dotconnect.secret');

        if (! Connect::enabled() || $secret === '') {
            throw new ConnectUnavailable('not_configured');
        }

        return Http::baseUrl(Connect::hub().'/api/connect/v'.Connect::CONTRACT)
            ->withToken($secret)
            ->withHeaders(['X-Dot-Platform' => Connect::platform()])
            ->acceptJson()
            ->timeout((int) config('dotconnect.http_timeout_seconds', 5));
    }
}
