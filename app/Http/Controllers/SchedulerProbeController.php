<?php

namespace App\Http\Controllers;

use App\Jobs\QueueHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * EA-6 (O-02, O-03): the public liveness probe for the two processes shared hosting gives no supervisor for: the scheduler tick and the
 * cron-driven queue worker. It says only how old each heartbeat is and how many failed jobs wait (counts and ages, no data); 503 when a
 * heartbeat is stale or failed jobs have piled up. GitHub's scheduler-watchdog workflow reads it every 15 minutes and fails, which
 * emails the owner.
 */
class SchedulerProbeController extends Controller
{
    public const SCHEDULER_STALE_SECONDS = 180;

    public const QUEUE_STALE_SECONDS = 900;

    /** More failed jobs than this is an alarm (a few are normal; a pile is a broken integration or mail server). */
    public const FAILED_JOBS_ALARM = 50;

    public function __invoke(): JsonResponse
    {
        $scheduler = $this->age('dot.scheduler_heartbeat');
        $queue = $this->age(QueueHeartbeat::KEY);
        $failed = $this->failedJobs();
        $healthy = $scheduler !== null && $scheduler <= self::SCHEDULER_STALE_SECONDS
            && $queue !== null && $queue <= self::QUEUE_STALE_SECONDS
            && $failed <= self::FAILED_JOBS_ALARM;

        return response()->json([
            'status' => $healthy ? 'ok' : 'stale',
            'scheduler' => ['age_seconds' => $scheduler, 'stale_after' => self::SCHEDULER_STALE_SECONDS],
            'queue' => ['age_seconds' => $queue, 'stale_after' => self::QUEUE_STALE_SECONDS],
            'failed_jobs' => ['count' => $failed, 'alarm_above' => self::FAILED_JOBS_ALARM],
        ], $healthy ? 200 : 503);
    }

    /** How many failed jobs wait. Asked of the queue's own failed-job provider, never by reading the table or showing a payload. */
    private function failedJobs(): int
    {
        try {
            return count(app('queue.failer')->ids());
        } catch (\Throwable) {
            return 0;
        }
    }

    private function age(string $key): ?int
    {
        $value = Cache::get($key);

        return is_string($value) ? max(0, (int) floor(Carbon::parse($value)->diffInSeconds(now()))) : null;
    }
}
