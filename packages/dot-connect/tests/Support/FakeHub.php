<?php

namespace Dot\Connect\Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for InfoDot: its own signing key, its JWKS, and the three Connect reads. Passes are signed exactly as
 * InfoDot signs them (RS256, `at+jwt`), so the verifier is tested against real signatures.
 */
class FakeHub
{
    public const URL = 'https://hub.test';

    public const KID = 'fake-hub-key';

    /** @var resource|\OpenSSLAsymmetricKey */
    private $key;

    /** @var array<string, array<string, mixed>|null> */
    public array $people = [];

    /** @var list<array<string, mixed>> */
    public array $platforms = [['key' => 'sheet', 'name' => 'Dot.Sheet', 'url' => 'https://sheet.hub.test', 'calls' => ['files' => ['documents.read']]], ['key' => 'files', 'name' => 'Dot.Files', 'url' => 'https://files.hub.test', 'calls' => []]];

    public bool $down = false;

    /** @var array<string, int> */
    public array $hits = ['jwks' => 0, 'registry' => 0, 'context' => 0, 'token' => 0];

    /** @var list<Request> */
    public array $requests = [];

    /** @var (\Closure(Request): mixed)|null what another platform (https://<key>.hub.test) answers; by default `{"ok": true}` to anything */
    public ?\Closure $elsewhere = null;

    /** @var array<string, mixed>|null a refusal for the next pass request */
    public ?array $refuse = null;

    /** @var list<string> companies that have stopped sharing: a pass request that names one is refused */
    public array $stopped = [];

    /** @var list<array{person: string, company: string}> the business choices platforms reported */
    public array $chosen = [];

    /** @var list<array<string, mixed>> the work updates platforms reported (contract 0.4) */
    public array $workUpdates = [];

    public function __construct()
    {
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    public function install(): static
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            // Another platform (https://<key>.hub.test) answers anything; everything else is left to the host's own fakes.
            if (! str_starts_with($request->url(), self::URL.'/')) {
                if (! str_ends_with((string) parse_url($request->url(), PHP_URL_HOST), '.hub.test')) {
                    return null;
                }

                return $this->elsewhere !== null ? ($this->elsewhere)($request) : Http::response(['ok' => true]);
            }

            $this->requests[] = $request;

            if ($this->down) {
                return Http::response('', 503);
            }

            if ($path === '/oauth/jwks') {
                $this->hits['jwks']++;

                return Http::response(['keys' => [$this->jwk()]]);
            }

            if ($path === '/api/connect/v1/registry') {
                $this->hits['registry']++;
                $etag = '"'.md5((string) json_encode($this->platforms)).'"';

                return $request->header('If-None-Match') === [$etag]
                    ? Http::response('', 304, ['ETag' => $etag])
                    : Http::response(['contract' => 1, 'platforms' => $this->platforms], 200, ['ETag' => $etag]);
            }

            if (preg_match('#^/api/connect/v1/people/([^/]+)/context$#', $path, $m) === 1) {
                $this->hits['context']++;
                $person = $this->people[rawurldecode($m[1])] ?? null;

                return $person === null ? Http::response(['error' => 'not_found'], 404) : Http::response($person);
            }

            if (preg_match('#^/api/connect/v1/people/([^/]+)/active-company$#', $path, $m) === 1 && $request->method() === 'PUT') {
                $uuid = rawurldecode($m[1]);
                $company = (string) ($request->data()['company'] ?? '');

                if (! isset($this->people[$uuid])) {
                    return Http::response(['error' => 'not_found'], 404);
                }

                if (! in_array($company, array_column($this->people[$uuid]['companies'] ?? [], 'uuid'), true)) {
                    return Http::response(['error' => 'forbidden'], 403);
                }

                $changed = ($this->people[$uuid]['active_company_uuid'] ?? null) !== $company;
                $this->people[$uuid]['active_company_uuid'] = $company;
                $this->chosen[] = ['person' => $uuid, 'company' => $company];

                return Http::response(['active_company_uuid' => $company, 'changed' => $changed]);
            }

            if ($path === '/api/connect/v1/work-updates' && $request->method() === 'POST') {
                $this->workUpdates[] = $request->data();

                return Http::response(['applied' => true]);
            }

            if ($path === '/api/connect/v1/token') {
                $this->hits['token']++;

                if ($this->refuse !== null) {
                    return Http::response($this->refuse, 400);
                }

                $ask = $request->data();

                if (isset($ask['company']) && in_array($ask['company'], $this->stopped, true)) {
                    return Http::response(['error' => 'invalid_grant'], 400);
                }

                $forPerson = isset($ask['subject']);

                return Http::response(['access_token' => $this->pass([
                    'aud' => $ask['audience'], 'azp' => 'sheet', 'scope' => $ask['scope'],
                    'use' => $forPerson ? 'on_behalf' : 'service', 'sub' => $forPerson ? $ask['subject'] : 'platform:sheet',
                ] + ($forPerson ? ['company' => $ask['company'], 'role' => 'editor', 'infodot_role' => 'member'] : [])), 'token_type' => 'Bearer', 'expires_in' => 300]);
            }

            return Http::response('', 404);
        });

        return $this;
    }

    /** A person InfoDot knows, in one company that may use the platform. */
    public function person(string $uuid, string $company = 'co-1', bool $allowed = true): void
    {
        $this->people[$uuid] = [
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => 'Ada'],
            'active_company_uuid' => $company,
            'companies' => [['uuid' => $company, 'name' => 'Northwind', 'role' => 'editor', 'infodot_role' => 'member', 'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_entitled']]],
        ];
    }

    /**
     * A signed pass. Defaults: a service pass from InfoDot to `files`.
     *
     * @param  array<string, mixed>  $claims  null removes a claim
     * @param  array<string, mixed>  $header
     */
    public function pass(array $claims = [], array $header = [], mixed $signWith = null): string
    {
        $claims = array_filter($claims + [
            'iss' => self::URL, 'aud' => 'files', 'azp' => 'infodot', 'sub' => 'platform:'.($claims['azp'] ?? 'infodot'), 'use' => 'service',
            'scope' => 'events.deliver', 'jti' => bin2hex(random_bytes(8)), 'iat' => time(), 'nbf' => time(), 'exp' => time() + 300,
        ], fn ($value) => $value !== null);
        $header = array_filter($header + ['typ' => 'at+jwt', 'alg' => 'RS256', 'kid' => self::KID], fn ($value) => $value !== null);

        $input = $this->b64((string) json_encode($header)).'.'.$this->b64((string) json_encode($claims));
        openssl_sign($input, $signature, $signWith ?? $this->key, OPENSSL_ALGO_SHA256);

        return $input.'.'.$this->b64($signature);
    }

    public function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @return array<string, string> */
    private function jwk(): array
    {
        $details = openssl_pkey_get_details($this->key);

        return ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => self::KID, 'n' => $this->b64($details['rsa']['n']), 'e' => $this->b64($details['rsa']['e'])];
    }
}
