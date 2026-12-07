<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Documents\Library;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Exceptions\DocumentRefused;
use Dot\Connect\Tests\DotConnectTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** The Dot.Files library as another platform uses it for a person: the right pass, the right request, plain failures. */
class DocumentLibraryTest extends DotConnectTestCase
{
    private const PERSON = 'person-1';

    private const COMPANY = 'co-1';

    /** @var list<Request> */
    private array $sent = [];

    /** Dot.Files answers every request with this, and what was sent is kept. */
    private function filesAnswers(mixed $body, int $status = 200, array $headers = []): void
    {
        $this->hub->elsewhere = function (Request $request) use ($body, $status, $headers) {
            $this->sent[] = $request;

            return Http::response($body, $status, $headers);
        };
    }

    private function library(): Library
    {
        return Library::for(self::PERSON, self::COMPANY);
    }

    public function test_a_search_goes_to_dot_files_with_a_read_pass_in_the_persons_name(): void
    {
        $this->filesAnswers(['documents' => [['uuid' => 'd-1', 'name' => 'Lease.pdf']], 'pointers' => [], 'next_before' => 7]);

        $found = $this->library()->search('lease', 10);

        $this->assertSame('d-1', $found['documents'][0]['uuid']);
        $this->assertSame(7, $found['next_before']);
        $this->assertStringStartsWith('https://files.hub.test/api/connect/v1/documents?', $this->sent[0]->url());
        $this->assertStringContainsString('search=lease', $this->sent[0]->url());

        $ask = collect($this->hub->requests)->last(fn (Request $r) => str_ends_with($r->url(), '/token'))->data();
        $this->assertSame(['files', 'documents.read', self::PERSON, self::COMPANY], [$ask['audience'], $ask['scope'], $ask['subject'], $ask['company']]);
        $this->assertStringStartsWith('Bearer ', $this->sent[0]->header('Authorization')[0]);
    }

    public function test_a_document_that_is_not_there_is_null_and_any_other_refusal_says_why(): void
    {
        $this->filesAnswers(['error' => 'not_found'], 404);
        $this->assertNull($this->library()->find('d-9'));

        $this->filesAnswers(['error' => 'no_access'], 403);

        try {
            $this->library()->find('d-9');
            $this->fail('a refusal should be thrown');
        } catch (DocumentRefused $e) {
            $this->assertSame(['no_access', 403], [$e->reason, $e->status]);
        }
    }

    public function test_content_comes_back_with_its_version_and_checksum(): void
    {
        $this->filesAnswers('a,b', 200, ['X-Dot-Document-Version' => '3', 'X-Dot-Document-Checksum' => 'abc']);

        $this->assertSame(['content' => 'a,b', 'version' => 3, 'checksum' => 'abc'], $this->library()->content('d-1'));
        $this->assertStringEndsWith('/documents/d-1/content', $this->sent[0]->url());
    }

    public function test_writes_carry_a_write_pass_and_an_idempotency_key(): void
    {
        $this->filesAnswers(['uuid' => 'd-2', 'version' => 1], 201);

        $this->library()->store('Q4.csv', 'a,b', 'export-0001');
        $this->library()->addVersion('d-2', 'a,b,c', 1);
        $this->library()->link('d-2', 'workbook', 'wb-1', 'Q4 forecast');
        $this->library()->registerPointer('workbook', 'wb-1', 'Q4 forecast', '/workbooks/wb-1');

        [$store, $version, $link, $pointer] = $this->sent;
        $this->assertSame(['POST', ['export-0001']], [$store->method(), $store->header('Idempotency-Key')]);
        $this->assertSame(['name' => 'Q4.csv', 'content_b64' => base64_encode('a,b')], $store->data());
        $this->assertSame(['content_b64' => base64_encode('a,b,c'), 'base_version' => 1], $version->data());
        $this->assertNotSame('', $version->header('Idempotency-Key')[0], 'a key is made up when none is given');
        $this->assertSame(['PUT', 'https://files.hub.test/api/connect/v1/documents/d-2/links'], [$link->method(), $link->url()]);
        $this->assertSame('/workbooks/wb-1', $pointer->data()['path']);

        $scopes = collect($this->hub->requests)->filter(fn (Request $r) => str_ends_with($r->url(), '/token'))->map(fn (Request $r) => $r->data()['scope'])->unique()->values()->all();
        $this->assertSame(['documents.write'], $scopes);
    }

    public function test_a_version_conflict_says_where_the_document_stands(): void
    {
        $this->filesAnswers(['error' => 'version_conflict', 'current_version' => 4, 'checksum' => 'abc'], 409);

        try {
            $this->library()->addVersion('d-2', 'mine', 2);
            $this->fail('a conflict should be thrown');
        } catch (DocumentRefused $e) {
            $this->assertSame('version_conflict', $e->reason);
            $this->assertSame(['current_version' => 4, 'checksum' => 'abc'], $e->details);
        }
    }

    public function test_dot_files_being_unwell_is_try_later_not_a_refusal(): void
    {
        $this->filesAnswers(['error' => 'access_unconfirmed'], 503);

        $this->expectException(ConnectUnavailable::class);
        $this->library()->search();
    }

    public function test_no_pass_from_infodot_means_no_request_to_dot_files(): void
    {
        $this->filesAnswers(['documents' => []]);
        $this->hub->refuse = ['error' => 'invalid_grant'];

        try {
            $this->library()->search();
            $this->fail('InfoDot refused the pass');
        } catch (ConnectUnavailable $e) {
            $this->assertSame('invalid_grant', $e->reason);
        }

        $this->assertSame([], $this->sent);
    }
}
