<?php

namespace Tests\Feature;

use App\Services\Licences\LicenceSignature;
use App\Services\Tax\TaxRuleWatch;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGigEscrow;
use Tests\TestCase;

/** EA-9: fixes for what the independent re-score found (F-1, S-1 and the small ones). */
class Ea9FixesTest extends TestCase
{
    use BuildsGigEscrow;
    use RefreshDatabase;

    public function test_a_minus_drawn_as_a_unicode_dash_is_a_minus(): void
    {
        foreach (["\u{2212}100.00", "\u{2013}100.00", "\u{2014}100.00", "\u{2010}100.00", "\u{FF0D}100.00", "R \u{2212}100.00", "100.00\u{2212}"] as $raw) {
            $this->assertSame(-10000, Money::parseLocalized($raw, 'en'), $raw);
        }

        $this->assertSame(-120050, Money::parseLocalized("\u{2212}1 200,50", 'eu'));
        $this->assertSame(10000, Money::parseLocalized('100.00', 'en'));
        $this->assertSame(-10000, Money::parseLocalized('(100.00)', 'en'));
    }

    public function test_a_gig_escrow_signature_that_names_the_path_is_accepted_and_the_old_form_can_be_refused(): void
    {
        $this->setUpGigEscrow();
        $ts = time();
        $headers = fn (string $signature) => $this->transformHeadersToServerVars(['X-InfoDot-Platform' => 'infodot', 'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => $signature, 'Accept' => 'application/json']);
        $bound = LicenceSignature::signRead($this->gigSecret, $ts, 'GET', '/api/gig-escrow/banks', '');

        $this->call('GET', '/api/gig-escrow/banks', [], [], [], $headers($bound))->assertOk();
        // the same signature does not work for another path: it cannot be replayed against another gig or endpoint
        $this->call('POST', '/api/gig-escrow/charges', [], [], [], $headers($bound))->assertStatus(401);

        // the old form (time and body only) still works while InfoDot moves over, and is refused once the switch is on
        $this->gigCall('GET', '/api/gig-escrow/banks')->assertOk();
        config(['gig_escrow.require_path_binding' => true]);
        $this->gigCall('GET', '/api/gig-escrow/banks')->assertStatus(401);
        $this->call('GET', '/api/gig-escrow/banks', [], [], [], $headers($bound))->assertOk();
    }

    public function test_the_confirm_dialog_focuses_cancel_not_the_destructive_button(): void
    {
        $js = file_get_contents(resource_path('js/fx/dialogs.js'));

        $this->assertStringContainsString("confirmDialog.querySelector('[data-fx-dialog-close]') || go).focus()", $js);
        $this->assertStringNotContainsString("showModal();\n        go.focus();", $js);
    }

    public function test_the_tax_notice_shows_readable_names_not_rule_keys(): void
    {
        $this->assertSame('Coida min assessment domestic', TaxRuleWatch::label('coida.min_assessment_domestic_cents'));
        $this->assertSame('Emp501 interim 2026', TaxRuleWatch::label('emp501.interim_2026'));
    }
}
