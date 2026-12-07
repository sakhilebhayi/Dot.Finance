<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Tests\DotConnectTestCase;

class StandardRoutesTest extends DotConnectTestCase
{
    private const PERSON = ['azp' => 'sheet', 'sub' => 'person-1', 'use' => 'on_behalf', 'company' => 'co-1', 'role' => 'editor'];

    public function test_switched_off_every_route_is_absent(): void
    {
        config(['dotconnect.enabled' => false]);

        $this->withPass()->getJson('/api/connect/v1/health')->assertNotFound();
        $this->withPass()->postJson('/api/connect/v1/events', [])->assertNotFound();
        $this->withPass(['scope' => 'summary.read'])->getJson('/api/connect/v1/summary?company=co-1')->assertNotFound();
    }

    public function test_without_a_platform_key_the_package_stays_off(): void
    {
        config(['dotconnect.platform' => null]);

        $this->withPass()->getJson('/api/connect/v1/health')->assertNotFound();
    }

    public function test_no_pass_or_a_bad_pass_is_401_and_says_nothing_else(): void
    {
        $this->flushHeaders()->getJson('/api/connect/v1/health')->assertStatus(401)->assertExactJson(['error' => 'invalid_token'])->assertHeader('WWW-Authenticate');
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer files-test-secret'])->getJson('/api/connect/v1/health')->assertStatus(401);
        $this->withPass(['aud' => 'finance'])->getJson('/api/connect/v1/health')->assertStatus(401)->assertExactJson(['error' => 'invalid_token']);
    }

    public function test_health_says_what_this_platform_offers(): void
    {
        $this->withPass()->getJson('/api/connect/v1/health')->assertOk()->assertJson([
            'platform' => 'files', 'contract' => 1, 'events' => true, 'offers' => ['summary' => false, 'records' => false, 'open' => false],
        ])->assertJsonPath('package', trim((string) file_get_contents(dirname(__DIR__, 2).'/VERSION')) === '' ? 'unknown' : collect(explode("\n", trim((string) file_get_contents(dirname(__DIR__, 2).'/VERSION'))))->last());
    }

    public function test_a_route_the_platform_has_not_built_answers_501(): void
    {
        $this->withPass(['scope' => 'summary.read'])->getJson('/api/connect/v1/summary?company=co-1')->assertStatus(501)->assertExactJson(['error' => 'not_implemented']);
        $this->withPass(self::PERSON + ['scope' => 'records.read'])->getJson('/api/connect/v1/records?type=invoice')->assertStatus(501);
        $this->withPass(self::PERSON)->getJson('/api/connect/v1/open?type=invoice&uuid=abc')->assertStatus(501);
    }

    public function test_summary_needs_its_scope_and_is_about_one_company(): void
    {
        $this->app->bind(SummaryProvider::class, fn () => new class implements SummaryProvider
        {
            public function summary(string $companyUuid, Pass $pass): ?array
            {
                return $companyUuid === 'co-1' ? ['files' => 12, 'asked_by' => $pass->caller] : null;
            }
        });

        $this->withPass(['azp' => 'analytics', 'scope' => 'documents.read'])->getJson('/api/connect/v1/summary?company=co-1')->assertStatus(403)->assertExactJson(['error' => 'insufficient_scope']);
        $this->withPass(['azp' => 'analytics', 'scope' => 'summary.read'])->getJson('/api/connect/v1/summary')->assertStatus(400);
        $this->withPass(['azp' => 'analytics', 'scope' => 'summary.read'])->getJson('/api/connect/v1/summary?company=co-2')->assertNotFound();
        $this->withPass(['azp' => 'analytics', 'scope' => 'summary.read'])->getJson('/api/connect/v1/summary?company=co-1')
            ->assertOk()->assertExactJson(['company_uuid' => 'co-1', 'summary' => ['files' => 12, 'asked_by' => 'analytics']])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_pass_for_a_person_cannot_be_pointed_at_another_company(): void
    {
        $this->app->bind(SummaryProvider::class, fn () => new class implements SummaryProvider
        {
            public function summary(string $companyUuid, Pass $pass): ?array
            {
                return ['company' => $companyUuid];
            }
        });

        $this->withPass(self::PERSON + ['scope' => 'summary.read'])->getJson('/api/connect/v1/summary?company=co-2')->assertStatus(400)->assertExactJson(['error' => 'invalid_company']);
        $this->withPass(self::PERSON + ['scope' => 'summary.read'])->getJson('/api/connect/v1/summary')->assertOk()->assertJsonPath('company_uuid', 'co-1');
    }

    public function test_records_are_only_ever_read_in_a_persons_name(): void
    {
        $this->app->bind(RecordsProvider::class, fn () => new class implements RecordsProvider
        {
            public function records(string $companyUuid, array $query, Pass $pass): ?array
            {
                return $query['type'] === 'invoice' ? [['uuid' => 'inv-1', 'type' => 'invoice', 'label' => 'INV-1 '.$query['search'].' '.$query['limit'].' '.$pass->personUuid]] : null;
            }
        });

        $this->withPass(['azp' => 'sheet', 'scope' => 'records.read'])->getJson('/api/connect/v1/records?type=invoice&company=co-1')->assertStatus(403);
        $this->withPass(self::PERSON + ['scope' => 'documents.read'])->getJson('/api/connect/v1/records?type=invoice')->assertStatus(403);
        $this->withPass(self::PERSON + ['scope' => 'records.read'])->getJson('/api/connect/v1/records?type=INVOICE;')->assertStatus(400);
        $this->withPass(self::PERSON + ['scope' => 'records.read'])->getJson('/api/connect/v1/records?type=payslip')->assertStatus(400)->assertExactJson(['error' => 'invalid_type']);
        $this->withPass(self::PERSON + ['scope' => 'records.read'])->getJson('/api/connect/v1/records?type=invoice&search=acme&limit=9999')
            ->assertOk()->assertExactJson(['company_uuid' => 'co-1', 'records' => [['uuid' => 'inv-1', 'type' => 'invoice', 'label' => 'INV-1 acme 50 person-1']]]);
    }

    public function test_open_resolves_a_reference_for_a_person_and_hides_why_it_is_missing(): void
    {
        $this->app->bind(ReferenceOpener::class, fn () => new class implements ReferenceOpener
        {
            public function open(string $type, string $uuid, Pass $pass): ?array
            {
                return $uuid === 'doc-1' ? ['url' => 'https://files.hub.test/f/doc-1', 'label' => 'Lease.pdf'] : null;
            }
        });

        $this->withPass(['azp' => 'sheet', 'scope' => 'documents.read'])->getJson('/api/connect/v1/open?type=file&uuid=doc-1')->assertStatus(403);
        $this->withPass(self::PERSON)->getJson('/api/connect/v1/open?type=file&uuid=../etc')->assertStatus(400);
        $this->withPass(self::PERSON)->getJson('/api/connect/v1/open?type=file&uuid=doc-2')->assertNotFound()->assertExactJson(['error' => 'not_found']);
        $this->withPass(self::PERSON)->getJson('/api/connect/v1/open?type=file&uuid=doc-1')->assertOk()->assertExactJson(['url' => 'https://files.hub.test/f/doc-1', 'label' => 'Lease.pdf']);
    }
}
