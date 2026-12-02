<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use App\Services\Privacy\PersonalDataExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** EA-7 (D-02): a person can download what is held about them, and only that. */
class Ea7PrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_export_holds_the_persons_own_ledger_and_no_secrets_and_nobody_elses_rows(): void
    {
        $me = User::factory()->create(['name' => 'Thandi Export', 'email' => 'thandi@example.test']);
        $other = User::factory()->create();
        Account::factory()->create(['user_id' => $me->id, 'name' => 'My cheque account']);
        Account::factory()->create(['user_id' => $other->id, 'name' => 'Somebody else account']);

        $data = app(PersonalDataExport::class)->build($me);
        $json = json_encode($data);

        $this->assertSame('thandi@example.test', $data['profile']['email']);
        $this->assertStringContainsString('My cheque account', $json);
        $this->assertStringNotContainsString('Somebody else account', $json);
        $this->assertStringNotContainsString('password', strtolower(json_encode(array_keys($data['profile']))));
        $this->assertArrayNotHasKey('sessions', $data['tables']);
    }

    public function test_the_download_is_post_only_and_a_file_nobody_else_can_fetch(): void
    {
        $me = User::factory()->withPersonalTeam()->create();

        $this->actingAs($me)->get('/profile/my-data')->assertStatus(405);
        $response = $this->actingAs($me)->post('/profile/my-data');

        $response->assertOk()->assertHeader('Content-Type', 'application/json; charset=utf-8');
        $this->assertStringContainsString('attachment; filename=', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_signed_out_visitor_is_never_given_a_file(): void
    {
        $this->post('/profile/my-data')->assertRedirect();
    }

    public function test_the_profile_page_offers_the_download(): void
    {
        $me = User::factory()->withPersonalTeam()->create();

        $this->actingAs($me)->get('/user/profile')->assertOk()->assertSee('Download my data');
    }
}
