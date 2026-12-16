<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPlatformCredential;
use Illuminate\Support\Str;
use RuntimeException;

/** Makes and revokes platform signing keys. The secret leaves Finance once, in the return value of issue(); it is never logged. */
final class BillingCredentials
{
    public const MAX_ACTIVE = 2;

    public function __construct(private readonly BillingAudit $audit) {}

    /** @return array{0: BillingPlatformCredential, 1: string} the key and its secret, shown once */
    public function issue(BillingPlatform $platform): array
    {
        $active = $platform->credentials()->whereNull('revoked_at')->count();

        if ($active >= self::MAX_ACTIVE) {
            throw new RuntimeException("{$platform->code} already has ".self::MAX_ACTIVE.' active keys: revoke one first.');
        }

        $secret = Str::random(48);
        $credential = $platform->credentials()->create(['key_id' => 'bk_'.$platform->code.'_'.Str::lower(Str::random(12)), 'secret' => $secret]);
        $this->audit->record('key.issued', 'platform', $platform->code, 'console', ['key_id' => $credential->key_id]);

        return [$credential, $secret];
    }

    public function revoke(string $keyId): BillingPlatformCredential
    {
        $credential = BillingPlatformCredential::query()->where('key_id', $keyId)->whereNull('revoked_at')->firstOrFail();
        $credential->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('key.revoked', 'platform', $credential->platform->code, 'console', ['key_id' => $credential->key_id]);

        return $credential;
    }
}
