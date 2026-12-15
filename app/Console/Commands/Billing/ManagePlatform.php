<?php

namespace App\Console\Commands\Billing;

use App\Models\Billing\BillingPlatform;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Adds a platform to the billing registry, or changes its name, webhook URL or status. Lists the registry when given no code. */
#[Signature('billing:platform {code? : Platform code, e.g. mines} {--name= : Display name} {--webhook= : HTTPS URL for Finance events} {--pause} {--resume}')]
#[Description('Add or change a platform in the billing registry (Billing API v1), or list the registry')]
class ManagePlatform extends Command
{
    public function handle(): int
    {
        $code = $this->argument('code');

        if ($code === null) {
            $this->table(['code', 'name', 'status', 'webhook', 'active keys'], BillingPlatform::query()->orderBy('code')->get()->map(fn (BillingPlatform $p) => [
                $p->code, $p->name, $p->status, $p->webhook_url ?? '-', $p->credentials()->whereNull('revoked_at')->count(),
            ])->all());

            return self::SUCCESS;
        }

        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/', (string) $code) !== 1) {
            $this->error('A platform code is 2 to 40 lowercase letters, digits or dashes, starting with a letter.');

            return self::FAILURE;
        }

        $webhook = $this->option('webhook');
        if ($webhook !== null && (filter_var($webhook, FILTER_VALIDATE_URL) === false || ! str_starts_with((string) $webhook, 'https://'))) {
            $this->error('The webhook URL must be an https:// URL.');

            return self::FAILURE;
        }

        if ($this->option('pause') && $this->option('resume')) {
            $this->error('Give --pause or --resume, not both.');

            return self::FAILURE;
        }

        $platform = BillingPlatform::query()->firstOrNew(['code' => $code]);

        if (! $platform->exists && ! $this->option('name')) {
            $this->error('A new platform needs --name.');

            return self::FAILURE;
        }

        $platform->fill(array_filter([
            'name' => $this->option('name'),
            'webhook_url' => $webhook,
            'status' => $this->option('pause') ? BillingPlatform::PAUSED : ($this->option('resume') ? BillingPlatform::ACTIVE : null),
        ], fn ($v) => $v !== null && $v !== false))->save();

        $this->info("{$platform->code}: {$platform->name}, {$platform->status}".($platform->webhook_url ? ", events to {$platform->webhook_url}" : ''));

        return self::SUCCESS;
    }
}
