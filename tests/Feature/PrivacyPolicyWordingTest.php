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
}
