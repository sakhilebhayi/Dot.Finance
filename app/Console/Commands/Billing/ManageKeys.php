<?php

namespace App\Console\Commands\Billing;

use App\Models\Billing\BillingPlatform;
use App\Services\Billing\BillingCredentials;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Makes a signing key for a platform (the secret is printed once, here, and never again), revokes one, or lists a platform's keys.
 * Rotation: make a second key, move the platform to it, revoke the first.
 */
#[Signature('billing:key {platform : Platform code} {--new : Make a key and print its secret once} {--revoke= : Key id to revoke}')]
#[Description('Make, revoke or list Billing API v1 signing keys for a platform')]
class ManageKeys extends Command
{
    public function handle(BillingCredentials $credentials): int
    {
        $platform = BillingPlatform::query()->where('code', (string) $this->argument('platform'))->first();

        if ($platform === null) {
            $this->error('No such platform. Add it first with billing:platform.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $revoked = $credentials->revoke((string) $this->option('revoke'));
            $this->info("Revoked {$revoked->key_id}.");

            return self::SUCCESS;
        }

        if ($this->option('new')) {
            try {
                [$credential, $secret] = $credentials->issue($platform);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Key id: {$credential->key_id}");
            $this->warn('Secret (shown once; put it in the platform\'s environment and nowhere else):');
            $this->line($secret);

            return self::SUCCESS;
        }

        $this->table(['key id', 'made', 'last used', 'revoked'], $platform->credentials()->orderBy('id')->get()->map(fn ($c) => [
            $c->key_id, $c->created_at?->toDateTimeString(), $c->last_used_at?->toDateTimeString() ?? '-', $c->revoked_at?->toDateTimeString() ?? '-',
        ])->all());

        return self::SUCCESS;
    }
}
