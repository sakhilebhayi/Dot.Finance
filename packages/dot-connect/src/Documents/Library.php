<?php

namespace Dot\Connect\Documents;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Exceptions\DocumentRefused;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * A company's document library in Dot.Files, used from another platform for the person working in it:
 * `Library::for($personUuid, $companyUuid)->search('lease')`. Every call carries a pass InfoDot issued in that
 * person's name, so Dot.Files applies their own permissions; this platform keeps a document's uuid and name, never a
 * copy of its content.
 *
 * Two ways to fail, kept apart on purpose: `ConnectUnavailable` (InfoDot or Dot.Files could not be reached; try
 * later) and `DocumentRefused` (Dot.Files answered no; `reason` says why).
 */
class Library
{
    public const PLATFORM = 'files';

    private function __construct(private string $personUuid, private string $companyUuid) {}

    public static function for(string $personUuid, string $companyUuid): self
    {
        return new self($personUuid, $companyUuid);
    }

    /**
     * Files in use, newest first, and on the first page the documents that live in other platforms.
     *
     * @return array{documents: list<array<string, mixed>>, pointers: list<array<string, mixed>>, next_before: int|null}
     */
    public function search(string $search = '', int $limit = 20, ?int $before = null): array
    {
        $body = $this->read()->get('/documents', array_filter(['search' => $search, 'limit' => $limit, 'before' => $before], fn ($v) => $v !== null && $v !== ''));
        $answer = $this->answer($body);

        return [
            'documents' => array_values((array) ($answer['documents'] ?? [])),
            'pointers' => array_values((array) ($answer['pointers'] ?? [])),
            'next_before' => isset($answer['next_before']) ? (int) $answer['next_before'] : null,
        ];
    }

    /** @return array<string, mixed>|null null when it is not there, or not the person's to see */
    public function find(string $uuid): ?array
    {
        try {
            return $this->answer($this->read()->get('/documents/'.rawurlencode($uuid)));
        } catch (DocumentRefused $e) {
            if ($e->reason === 'not_found') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The content, for this one use. Hold it only as long as the work needs it.
     *
     * @return array{content: string, version: int, checksum: string}
     */
    public function content(string $uuid): array
    {
        $response = $this->send(fn () => $this->read()->accept('application/octet-stream')->get('/documents/'.rawurlencode($uuid).'/content'));

        if (! $response->successful()) {
            throw $this->refusal($response);
        }

        return [
            'content' => $response->body(),
            'version' => (int) $response->header('X-Dot-Document-Version'),
            'checksum' => (string) $response->header('X-Dot-Document-Checksum'),
        ];
    }

    /**
     * File a new document. `$key` names this piece of work: sending it again with the same key files nothing twice.
     *
     * @return array<string, mixed>
     */
    public function store(string $name, string $content, ?string $key = null, ?string $folder = null): array
    {
        return $this->answer($this->write($key)->post('/documents', array_filter(['name' => $name, 'content_b64' => base64_encode($content), 'folder' => $folder], fn ($v) => $v !== null)));
    }

    /**
     * New content for a document, as its next version. With `$baseVersion`, refused (`version_conflict`) when the
     * document moved on since that version was read.
     *
     * @return array<string, mixed>
     */
    public function addVersion(string $uuid, string $content, ?int $baseVersion = null, ?string $key = null): array
    {
        return $this->answer($this->write($key)->post('/documents/'.rawurlencode($uuid).'/versions', array_filter(['content_b64' => base64_encode($content), 'base_version' => $baseVersion], fn ($v) => $v !== null)));
    }

    /**
     * A record here uses the document ("Used in" on its page in Dot.Files). Saying so again only refreshes the label.
     *
     * @return array<string, mixed>
     */
    public function link(string $uuid, string $recordType, string $recordUuid, string $label, string $relation = 'attached'): array
    {
        return $this->answer($this->write(null)->put('/documents/'.rawurlencode($uuid).'/links', ['record_type' => $recordType, 'record_uuid' => $recordUuid, 'label' => $label, 'relation' => $relation]));
    }

    public function unlink(string $uuid, string $recordType, string $recordUuid, ?string $relation = null): int
    {
        return (int) ($this->answer($this->write(null)->delete('/documents/'.rawurlencode($uuid).'/links', array_filter(['record_type' => $recordType, 'record_uuid' => $recordUuid, 'relation' => $relation], fn ($v) => $v !== null)))['removed'] ?? 0);
    }

    /**
     * List a document that lives in this platform in the company's library: its title, and the path it opens at here
     * (a path, never a full address: Dot.Files decides where this platform is).
     *
     * @return array<string, mixed>
     */
    public function registerPointer(string $type, string $uuid, string $title, string $path): array
    {
        return $this->answer($this->write(null)->put('/documents/pointers', ['type' => $type, 'uuid' => $uuid, 'title' => $title, 'path' => $path]));
    }

    public function removePointer(string $type, string $uuid): int
    {
        return (int) ($this->answer($this->write(null)->delete('/documents/pointers', ['type' => $type, 'uuid' => $uuid]))['removed'] ?? 0);
    }

    // ---- plumbing ----------------------------------------------------------------------------------

    private function read(): PendingRequest
    {
        return Connect::call(self::PLATFORM, ['documents.read'], $this->personUuid, $this->companyUuid);
    }

    private function write(?string $key): PendingRequest
    {
        return Connect::call(self::PLATFORM, ['documents.write'], $this->personUuid, $this->companyUuid)
            ->asJson()->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /**
     * @param  Response|callable(): Response  $response
     * @return array<string, mixed>
     */
    private function answer(Response|callable $response): array
    {
        $response = $response instanceof Response ? $response : $this->send($response);

        if (! $response->successful()) {
            throw $this->refusal($response);
        }

        return (array) $response->json();
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ConnectUnavailable('unreachable', 'Dot.Files could not be reached.');
        }
    }

    private function refusal(Response $response): \Throwable
    {
        // Dot.Files itself being unwell, or unsure of the person for now, is "try later", not a refusal.
        if ($response->serverError() || $response->status() === 429) {
            return new ConnectUnavailable('unreachable', 'Dot.Files could not answer (HTTP '.$response->status().').');
        }

        $body = (array) $response->json();

        return new DocumentRefused((string) ($body['error'] ?? 'refused'), $response->status(), array_diff_key($body, ['error' => true]));
    }
}
