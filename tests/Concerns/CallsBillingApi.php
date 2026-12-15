<?php

namespace Tests\Concerns;

use App\Models\Billing\BillingPlatform;
use App\Services\Billing\BillingCredentials;
use App\Services\Billing\BillingSignature;
use Illuminate\Testing\TestResponse;

/** Signs Billing API v1 calls the way a platform does. */
trait CallsBillingApi
{
    /** @var array<string, array{key: string, secret: string}> */
    protected array $billingKeys = [];

    protected function billingPlatform(string $code = 'mines', array $over = []): BillingPlatform
    {
        config(['billing.api_enabled' => true]);
        $platform = BillingPlatform::query()->create($over + ['code' => $code, 'name' => ucfirst($code)]);
        [$credential, $secret] = app(BillingCredentials::class)->issue($platform);
        $this->billingKeys[$code] = ['key' => $credential->key_id, 'secret' => $secret];

        return $platform;
    }

    /** @param array<string, mixed>|null $body */
    protected function billingCall(string $method, string $path, ?array $body = null, string $platform = 'mines', array $headers = [], ?int $timestamp = null, ?string $secret = null): TestResponse
    {
        $raw = $body === null ? '' : (string) json_encode($body);
        $timestamp ??= time();
        $key = $this->billingKeys[$platform] ?? ['key' => 'bk_none', 'secret' => 'none'];
        $path = '/'.ltrim($path, '/');

        $server = $this->transformHeadersToServerVars($headers + [
            'X-Dot-Platform' => $platform, 'X-Dot-Key-Id' => $key['key'], 'X-Dot-Timestamp' => (string) $timestamp,
            'X-Dot-Signature' => BillingSignature::sign($secret ?? $key['secret'], $timestamp, $method, (string) parse_url($path, PHP_URL_PATH), $raw),
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]);

        return $this->call($method, $path, [], [], [], $server, $raw);
    }
}
