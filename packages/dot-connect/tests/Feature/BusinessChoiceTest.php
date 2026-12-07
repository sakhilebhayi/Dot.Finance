<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Http\Middleware\ReportBusinessChoice;
use Dot\Connect\Tests\DotConnectTestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;

/**
 * The business a person chooses in a platform's own switcher is reported to InfoDot (R-81 phase 3), after the answer
 * has gone out, and only for the platform's switch routes.
 */
class BusinessChoiceTest extends DotConnectTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The middleware itself, not the host's whole web group: the suite runs inside every platform that holds the package.
        Route::middleware(ReportBusinessChoice::class)->put('/_switch', fn () => redirect('/'))->name('current-team.update');
        Route::middleware(ReportBusinessChoice::class)->put('/_refused', fn () => abort(403))->name('refused.switch');
        Route::middleware(ReportBusinessChoice::class)->get('/_page', fn () => 'ok')->name('some.page');

        $this->hub->person('person-1', 'co-1');
        $this->hub->people['person-1']['companies'][] = ['uuid' => 'co-2', 'name' => 'Southwind', 'role' => 'editor', 'infodot_role' => 'member', 'access' => ['allowed' => true, 'reason' => null]];
    }

    private function person(?string $person = 'person-1', ?string $company = 'co-2'): GenericUser
    {
        return new GenericUser(['id' => 1, 'password' => 'x', 'remember_token' => null, 'infodot_user_uuid' => $person, 'currentTeam' => $company === null ? null : (object) ['infodot_team_uuid' => $company]]);
    }

    public function test_a_switch_here_is_reported_to_infodot(): void
    {
        $this->actingAs($this->person())->put('/_switch')->assertRedirect('/');

        $this->assertSame([['person' => 'person-1', 'company' => 'co-2']], $this->hub->chosen);
    }

    public function test_only_the_switch_route_reports_and_only_when_it_went_through(): void
    {
        config(['dotconnect.business_choice.routes' => ['current-team.update', 'refused.switch']]);

        $this->actingAs($this->person())->get('/_page')->assertOk();
        $this->actingAs($this->person())->put('/_refused')->assertForbidden();

        $this->assertSame([], $this->hub->chosen);
    }

    public function test_nothing_is_reported_for_someone_or_a_business_infodot_does_not_know_or_with_connect_off(): void
    {
        $this->actingAs($this->person(null))->put('/_switch');
        $this->actingAs($this->person('person-1', null))->put('/_switch');
        $this->put('/_switch');

        config(['dotconnect.enabled' => false]);
        $this->actingAs($this->person())->put('/_switch')->assertRedirect('/');

        config(['dotconnect.enabled' => true, 'dotconnect.business_choice.routes' => []]);
        $this->actingAs($this->person())->put('/_switch');

        $this->assertSame([], $this->hub->chosen);
    }

    public function test_infodot_being_down_or_refusing_never_breaks_the_switch(): void
    {
        $this->hub->down = true;
        $this->actingAs($this->person())->put('/_switch')->assertRedirect('/');

        $this->hub->down = false;
        $this->actingAs($this->person('person-1', 'co-9'))->put('/_switch')->assertRedirect('/');

        $this->assertSame([], $this->hub->chosen);
    }

    public function test_a_platform_that_names_its_columns_differently_says_so(): void
    {
        config(['dotconnect.business_choice.person' => 'hub_uuid', 'dotconnect.business_choice.company' => 'hub_company']);
        $user = new GenericUser(['id' => 1, 'password' => 'x', 'remember_token' => null, 'hub_uuid' => 'person-1', 'currentTeam' => (object) ['hub_company' => 'co-2']]);

        $this->actingAs($user)->put('/_switch');

        $this->assertSame([['person' => 'person-1', 'company' => 'co-2']], $this->hub->chosen);
    }
}
