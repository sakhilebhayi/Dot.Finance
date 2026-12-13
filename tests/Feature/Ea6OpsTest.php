<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EA-6: the probe the watchdog reads, the deep health check, and the repository's own gates. */
class Ea6OpsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_scheduler_probe_is_stale_without_heartbeats_and_ok_with_fresh_ones(): void
    {
        Cache::forget('dot.scheduler_heartbeat');
        Cache::forget(QueueHeartbeat::KEY);
        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('status', 'stale');

        Cache::forever('dot.scheduler_heartbeat', now()->toIso8601String());
        (new QueueHeartbeat)->handle();
        $this->getJson('/up/scheduler')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('failed_jobs.count', 0);
    }

    public function test_a_pile_of_failed_jobs_turns_the_probe_red_without_showing_any_of_them(): void
    {
        Cache::forever('dot.scheduler_heartbeat', now()->toIso8601String());
        (new QueueHeartbeat)->handle();

        foreach (range(1, 51) as $i) {
            DB::table('failed_jobs')->insert(['uuid' => "00000000-0000-0000-0000-0000000000{$i}", 'connection' => 'database', 'queue' => 'default', 'payload' => '{"secret":"x"}', 'exception' => 'boom', 'failed_at' => now()]);
        }

        $response = $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('failed_jobs.count', 51);
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_the_heartbeats_are_scheduled_and_stay_on_under_the_essential_cron_order(): void
    {
        $names = collect(app(Schedule::class)->events())->map(fn ($e) => (string) ($e->description ?? ''))->implode(' ');

        $this->assertStringContainsString('scheduler-heartbeat', $names);
        $this->assertStringContainsString('queue-heartbeat', $names);
        $this->assertContains('heartbeat', config('dot_cron.always'));
    }

    public function test_the_health_check_still_answers_ok_with_a_working_database_and_disk(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_the_repository_carries_its_security_contact_and_gates(): void
    {
        $this->assertFileExists(public_path('.well-known/security.txt'));
        $this->assertStringContainsString('Contact: mailto:', file_get_contents(public_path('.well-known/security.txt')));
        $this->assertFileExists(base_path('SECURITY.md'));
        $this->assertFileExists(base_path('.github/dependabot.yml'));
        $this->assertFileExists(base_path('phpstan-baseline.neon'));
        $this->assertStringNotContainsString('app/Console/Kernel.php', file_get_contents(base_path('phpstan.neon.dist')));

        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
        $this->assertStringContainsString('./vendor/bin/pint --test', $ci);
        $this->assertStringContainsString('vendor/bin/phpstan analyse', $ci);
        $this->assertStringContainsString('composer audit --locked', $ci);
        $this->assertStringContainsString('cancel-in-progress: ${{ github.event_name == \'pull_request\' }}', $ci);
        $this->assertSame([], glob(base_path('tests/**/*.php-e')) ?: []);
    }

    public function test_the_watchdog_asks_the_public_domain_the_certificate_covers(): void
    {
        $watchdog = file_get_contents(base_path('.github/workflows/scheduler-watchdog.yml'));

        // The certificate names finance.infodot.co.za; the deploy host is a raw
        // address, so every probe sent there failed the TLS check.
        $this->assertStringContainsString('https://finance.infodot.co.za/up/scheduler', $watchdog);
        $this->assertStringNotContainsString('secrets.DEPLOY_HOST', $watchdog);
    }
}
