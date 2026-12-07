<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Passes;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Hub\Registry;
use Dot\Connect\Jwt\PassVerifier;
use Dot\Connect\Support\Connect;
use Dot\Connect\Tests\DotConnectTestCase;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Support\Facades\Http;

class HubClientsTest extends DotConnectTestCase
{
    public function test_the_platform_names_itself_and_proves_it_with_its_secret_to_infodot_only(): void
    {
        app(Registry::class)->all();

        $request = $this->hub->requests[0];
        $this->assertSame(FakeHub::URL.'/api/connect/v1/registry', $request->url());
        $this->assertSame(['files'], $request->header('X-Dot-Platform'));
        $this->assertSame(['Bearer files-test-secret'], $request->header('Authorization'));
    }

    public function test_the_registry_is_kept_and_infodot_is_only_asked_whether_it_changed(): void
    {
        $registry = app(Registry::class);

        $this->assertSame('https://sheet.hub.test', $registry->url('sheet'));
        $this->assertSame(['documents.read'], $registry->scopesFor('sheet', 'files'));
        $this->assertSame([], $registry->scopesFor('files', 'sheet'));
        $registry->all();
        $this->assertSame(1, $this->hub->hits['registry']);

        $this->travel(6)->minutes();
        $registry->all();
        $this->assertSame(2, $this->hub->hits['registry']);
        $this->assertNotEmpty($this->hub->requests[1]->header('If-None-Match'), 'the second read sends the fingerprint back');
        $this->assertSame('Dot.Sheet', $registry->platform('sheet')['name']);
    }

    public function test_when_infodot_is_down_the_last_copy_is_used_then_the_bundled_list(): void
    {
        $registry = app(Registry::class);
        $registry->all();

        $this->hub->down = true;
        $this->travel(6)->minutes();
        $this->assertSame('https://sheet.hub.test', $registry->url('sheet'));

        $registry->forget();
        $bundled = $registry->platform('sheet');
        $this->assertTrue($bundled['bundled']);
        $this->assertSame('https://sheets.infodot.co.za', $bundled['url']);
        $this->assertSame([], $registry->scopesFor('sheet', 'files'), 'the bundled list grants nothing');
    }

    public function test_an_unknown_platform_has_no_address(): void
    {
        $this->expectException(ConnectUnavailable::class);

        app(Registry::class)->url('nonesuch');
    }

    public function test_a_persons_context_is_read_at_most_once_a_minute(): void
    {
        $this->hub->person('person-1');
        $context = app(PersonContext::class);

        $this->assertSame('editor', $context->company('person-1', 'co-1')['role']);
        $this->assertTrue($context->mayWorkIn('person-1', 'co-1'));
        $this->assertFalse($context->mayWorkIn('person-1', 'co-2'));
        $this->assertSame(1, $this->hub->hits['context']);

        $this->travel(61)->seconds();
        $context->for('person-1');
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_may_work_nowhere(): void
    {
        $context = app(PersonContext::class);

        $this->assertNull($context->for('stranger'));
        $this->assertFalse($context->mayWorkIn('stranger', 'co-1'));
    }

    public function test_a_company_that_may_not_use_the_platform_is_refused(): void
    {
        $this->hub->person('person-1', 'co-1', false);

        $this->assertFalse(app(PersonContext::class)->mayWorkIn('person-1', 'co-1'));
    }

    public function test_when_infodot_is_down_the_last_answer_holds_for_fifteen_minutes_and_then_it_fails_closed(): void
    {
        $this->hub->person('person-1');
        $context = app(PersonContext::class);
        $context->for('person-1');

        $this->hub->down = true;
        $this->travel(14)->minutes();
        $this->assertTrue($context->mayWorkIn('person-1', 'co-1'));

        $this->travel(2)->minutes();
        $this->expectException(ConnectUnavailable::class);
        $context->mayWorkIn('person-1', 'co-1');
    }

    public function test_with_no_earlier_answer_and_infodot_down_it_fails_closed_at_once(): void
    {
        $this->hub->down = true;

        $this->expectException(ConnectUnavailable::class);
        app(PersonContext::class)->for('person-1');
    }

    public function test_a_pass_is_asked_for_once_and_reused_until_shortly_before_it_runs_out(): void
    {
        $passes = app(Passes::class);

        $first = $passes->service('files', ['documents.read']);
        $this->assertSame($first, $passes->service('files', ['documents.read']));
        $this->assertSame(1, $this->hub->hits['token']);
        $this->assertNotSame($first, $passes->service('files', ['documents.write']));

        $this->travel(271)->seconds();
        $passes->service('files', ['documents.read']);
        $this->assertSame(3, $this->hub->hits['token']);
    }

    public function test_a_pass_for_a_person_names_them_and_is_dropped_when_something_about_them_changes(): void
    {
        $passes = app(Passes::class);

        $pass = $passes->onBehalf('files', ['documents.read'], 'person-1', 'co-1');
        $read = app(PassVerifier::class)->verify($pass);
        $this->assertSame(['person-1', 'co-1', 'sheet'], [$read->personUuid, $read->companyUuid, $read->caller]);

        $ask = collect($this->hub->requests)->last(fn ($request) => str_ends_with($request->url(), '/token'))->data();
        $this->assertSame('urn:ietf:params:oauth:grant-type:token-exchange', $ask['grant_type']);

        $passes->forgetPerson('person-1');
        $passes->onBehalf('files', ['documents.read'], 'person-1', 'co-1');
        $this->assertSame(2, $this->hub->hits['token']);
    }

    public function test_a_refusal_from_infodot_carries_its_reason_and_is_not_kept(): void
    {
        $this->hub->refuse = ['error' => 'invalid_grant'];

        try {
            app(Passes::class)->onBehalf('files', ['documents.read'], 'person-1', 'co-1');
            $this->fail('a refused pass was returned');
        } catch (ConnectUnavailable $e) {
            $this->assertSame('invalid_grant', $e->reason);
        }

        $this->hub->refuse = null;
        $this->assertNotSame('', app(Passes::class)->onBehalf('files', ['documents.read'], 'person-1', 'co-1'));
    }

    public function test_calling_another_platform_goes_to_its_registry_address_with_a_pass(): void
    {
        Connect::call('sheet', ['documents.read'], 'person-1', 'co-1')->get('/open', ['type' => 'spreadsheet', 'uuid' => 'abc']);

        $sent = Http::recorded(fn ($request) => str_starts_with($request->url(), 'https://sheet.hub.test/'))->first()[0];
        $this->assertStringStartsWith('https://sheet.hub.test/api/connect/v1/open?', $sent->url());
        $this->assertStringStartsWith('Bearer ey', $sent->header('Authorization')[0]);
        $this->assertStringNotContainsString('files-test-secret', $sent->header('Authorization')[0], 'the secret never goes to another platform');
    }

    public function test_a_call_about_one_company_names_it_and_is_refused_once_that_company_stops_sharing(): void
    {
        $this->assertNotSame('', app(Passes::class)->service('files', ['documents.read'], 'co-1'));
        $ask = collect($this->hub->requests)->last(fn ($request) => str_ends_with($request->url(), '/token'))->data();
        $this->assertSame(['client_credentials', 'co-1'], [$ask['grant_type'], $ask['company']]);

        $this->hub->stopped = ['co-2'];

        try {
            Connect::call('files', ['documents.read'], null, 'co-2');
            $this->fail('a pass was issued for a company that stopped sharing');
        } catch (ConnectUnavailable $e) {
            $this->assertSame('invalid_grant', $e->reason);
        }

        $unnamed = collect($this->hub->requests)->count();
        app(Passes::class)->service('files', ['documents.write']);
        $this->assertArrayNotHasKey('company', collect($this->hub->requests)->last()->data(), 'no company is sent when the call is about none');
        $this->assertSame($unnamed + 1, collect($this->hub->requests)->count());
    }

    public function test_a_business_chosen_here_is_reported_to_infodot_and_the_next_read_is_fresh(): void
    {
        $this->hub->person('person-1', 'co-1');
        $this->hub->people['person-1']['companies'][] = ['uuid' => 'co-2', 'name' => 'Southwind', 'role' => 'editor', 'infodot_role' => 'member', 'access' => ['allowed' => true, 'reason' => null]];
        $context = app(PersonContext::class);
        $this->assertSame('co-1', $context->for('person-1')['active_company_uuid']);

        $this->assertTrue($context->choose('person-1', 'co-2'));
        $this->assertSame([['person' => 'person-1', 'company' => 'co-2']], $this->hub->chosen);
        $this->assertSame('co-2', $context->for('person-1')['active_company_uuid'], 'the kept copy was dropped');

        $this->assertFalse($context->choose('person-1', 'co-9'), 'a company the person is not in');
        $this->assertFalse($context->choose('nobody', 'co-1'));

        $this->hub->down = true;
        $this->assertFalse($context->choose('person-1', 'co-1'), 'InfoDot being down never throws here');
    }

    public function test_the_open_in_list_comes_from_the_registry_and_builds_addresses_from_it_alone(): void
    {
        $this->hub->platforms[] = ['key' => 'sheet2', 'name' => 'Dot.Grid', 'url' => 'https://sheet2.hub.test', 'available' => false, 'opens' => [['from' => 'files', 'label' => 'Open in Dot.Grid', 'extensions' => ['csv'], 'path' => '/open/files/{uuid}']]];
        $this->hub->platforms[0]['opens'] = [
            ['from' => 'files', 'label' => 'Open in Dot.Sheet', 'extensions' => ['csv', 'xlsx'], 'path' => '/open/files/{uuid}'],
            ['from' => 'docs', 'label' => 'Not for files', 'extensions' => ['csv'], 'path' => '/open/docs/{uuid}'],
            ['from' => 'files', 'label' => 'Bad address', 'extensions' => ['csv'], 'path' => 'https://elsewhere.test/{uuid}'],
        ];
        $registry = app(Registry::class);

        $this->assertSame(
            [['platform' => 'sheet', 'name' => 'Dot.Sheet', 'label' => 'Open in Dot.Sheet', 'url' => 'https://sheet.hub.test/open/files/abc%2F..']],
            $registry->opens('files', '.CSV', 'abc/..'),
        );
        $this->assertSame([], $registry->opens('files', 'pdf', 'abc'));
        $this->assertSame([], $registry->opens('sheet', 'csv', 'abc'));
    }

    public function test_switched_off_or_without_a_secret_nothing_is_sent(): void
    {
        config(['dotconnect.secret' => null]);

        try {
            app(Passes::class)->service('files', ['documents.read']);
            $this->fail('asked without a secret');
        } catch (ConnectUnavailable $e) {
            $this->assertSame('not_configured', $e->reason);
        }

        $this->assertSame([], $this->hub->requests);
    }
}
