<?php

namespace Tests\Feature;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use App\Support\Ui\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EA-4: the profile page for people InfoDot signs in, the one-current-page sidebar, and the one date format. */
class Ea4ScreensTest extends TestCase
{
    use RefreshDatabase;

    private function infoDotPerson(): User
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => 'sso-person@example.test']);
        $user->forceFill(['infodot_user_uuid' => (string) Str::uuid()])->save();

        return $user;
    }

    public function test_a_person_signed_in_through_infodot_sees_no_password_two_factor_sessions_or_delete(): void
    {
        $page = $this->actingAs($this->infoDotPerson())->get(route('profile.show'))->assertOk();

        foreach (['Update password', 'Two-factor authentication', 'Browser sessions', 'Delete account', 'Log out other browser sessions'] as $gone) {
            $page->assertDontSee($gone);
        }
        $page->assertSee('Sign-in and security')->assertSee('Manage sign-in on InfoDot')->assertSee('/user/profile/edit', false);
        $page->assertSee('sso-person@example.test');
        $this->assertMatchesRegularExpression('/<input[^>]*id="email"[^>]*readonly/', $page->getContent(), 'the email cannot be edited here');
    }

    public function test_a_person_with_a_local_password_still_gets_every_security_control(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        $page = $this->actingAs($user)->get(route('profile.show'))->assertOk();

        $page->assertSee('Update password')->assertSee('Browser sessions')->assertSee('Delete account')->assertDontSee('Manage sign-in on InfoDot');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="email"[^>]*readonly/', $page->getContent());
    }

    public function test_the_email_of_an_infodot_account_is_not_changed_by_the_profile_form(): void
    {
        $user = $this->infoDotPerson();

        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'New Name', 'email' => 'someone-else@example.test']);

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('sso-person@example.test', $user->email, 'InfoDot owns the address');
    }

    public function test_only_one_sidebar_entry_is_current_on_a_report_page_and_on_the_tax_overview(): void
    {
        foreach (['reports.profit-loss' => 'profit-loss', 'reports.index' => 'reports-hub', 'reports.cash-flow' => 'cash-flow', 'tax.index' => 'tax-overview', 'tax.vat.index' => 'vat', 'tax.calendar.index' => 'tax-calendar'] as $route => $key) {
            $current = collect(Navigation::resolved($route))->flatMap(fn ($g) => $g['items'])->where('active', true)->pluck('key')->all();
            $this->assertSame([$key], $current, "{$route} marks exactly one entry");
        }

        $this->assertSame([], collect(Navigation::resolved('profile.show'))->flatMap(fn ($g) => $g['items'])->where('active', true)->all(), 'a page in no group marks nothing');
    }

    public function test_a_report_page_marks_one_link_as_the_current_page_in_the_sidebar(): void
    {
        $user = User::factory()->withPersonalTeam()->create();

        $html = $this->actingAs($user)->get(route('reports.cash-flow'))->assertOk()->getContent();

        preg_match_all('/<a [^>]*class="fx-nav__item"[^>]*aria-current="page"/', $html, $m);
        $this->assertCount(1, $m[0]);
    }

    public function test_dates_are_written_one_way(): void
    {
        $this->assertSame('2 Dec 2026', fx_date(Carbon::parse('2026-12-02 15:00')));
        $this->assertSame('2 Dec 2026', fx_date('2026-12-02'));
        $this->assertSame('2 Dec 2026', fx_date('2026-12-02 15:30:00'));
        $this->assertSame('2 Dec 2026 15:30', fx_date(Carbon::parse('2026-12-02 15:30'), 'j M Y H:i'));
        $this->assertSame('', fx_date(null));
        $this->assertSame('no start date', fx_date('no start date'), 'text is not a date and is left alone');
    }

    public function test_the_account_button_script_and_the_table_wrapper_are_in_the_bundle(): void
    {
        $this->assertStringContainsString('fx/a11y', (string) file_get_contents(base_path('resources/js/app.js')));
        $this->actingAs(User::factory()->withPersonalTeam()->create());
        $wrapper = view('components.fx.table', ['caption' => 'Roles', 'scroll' => true, 'slot' => '<tr><td>x</td></tr>'])->render();
        $this->assertStringContainsString('tabindex="0" role="region" aria-label="Roles"', $wrapper);
        $plain = view('components.fx.table', ['caption' => 'Roles', 'slot' => '<tr><td>x</td></tr>'])->render();
        $this->assertStringNotContainsString('tabindex', $plain);
    }
}
