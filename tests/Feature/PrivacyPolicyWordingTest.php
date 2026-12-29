<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The Privacy Policy says who sees a business's books and what purchase requests, orders and stock keep (owner, 2026-12-28). */
class PrivacyPolicyWordingTest extends TestCase
{
    public function test_the_policy_covers_the_people_of_a_business_and_its_purchases(): void
    {
        $this->get(route('policy.show'))->assertOk()
            ->assertSee('Purchases and stock:')
            ->assertSee('according to the role each one holds')
            ->assertSee('but not the reason for the purchase')
            ->assertSee('Email sent for your business:')
            ->assertSee('to stop further reminders')
            ->assertSee('stay with the business when you delete your account')
            ->assertDontSee('single-user platform');
    }

    public function test_the_policy_says_what_is_kept_and_what_is_switched_off(): void
    {
        // No number of days while the clean-ups are paused (owner, 2026-12-29).
        $this->get(route('policy.show'))->assertOk()
            ->assertSee('Your books:', false)
            ->assertSee('only when you type it or upload a statement', false)
            ->assertSee('It is switched off.', false)
            ->assertSee('the deletion is refused and we tell you why', false)
            ->assertSee('choose <strong>Download my data</strong>', false)
            ->assertSee('It does not receive transactions, descriptions or names', false)
            ->assertDontSee('does not import or sync')
            ->assertDontSee('salted hash')
            ->assertDontSee('Claude models');

        $this->assertDoesNotMatchRegularExpression('/\d+ (days|months|years)/', (string) file_get_contents(resource_path('markdown/policy.md')));
    }
}
