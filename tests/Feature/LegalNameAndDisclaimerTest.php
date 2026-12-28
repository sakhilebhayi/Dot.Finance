<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The legal pages name the registered company, and the terms open by saying that this is guidance and not advice. */
class LegalNameAndDisclaimerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_legal_pages_name_the_registered_company(): void
    {
        foreach (['terms.show', 'policy.show'] as $page) {
            $this->get(route($page))->assertOk()
                ->assertSee('BluePin Media, trading as BluPin Inc')
                ->assertDontSee('BluePin Inc');
        }
    }

    public function test_the_terms_say_that_this_is_guidance_and_not_advice(): void
    {
        $this->get(route('terms.show'))->assertOk()
            ->assertSeeInOrder(['Please read this first', 'general information', 'not financial, investment, tax, legal, accounting', 'has not been tested in real businesses', 'registered professional', 'Consumer Protection Act']);
    }
}
