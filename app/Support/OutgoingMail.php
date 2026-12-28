<?php

namespace App\Support;

use App\Models\Sales\SalesProfile;
use App\Support\Ledger\LedgerContext;

/**
 * Whether this server sends email at all, and the address a business's customers and suppliers answer to. Every page and service that
 * emails somebody asks here first, so that none of them says a message left when it was only written to a file.
 */
final class OutgoingMail
{
    public const OFF = 'Dot.Finance does not send email yet.';

    public const NO_REPLY_ADDRESS = 'Add your business\'s email address to the business profile first. Replies go to it.';

    /** The log mailer only writes to a file: with it nothing reaches anybody. */
    public static function isOn(): bool
    {
        return config('mail.default') !== 'log';
    }

    /** The business's own address, which replies go to. Null when it has not given one. */
    public static function replyAddress(LedgerContext $context): ?string
    {
        return SalesProfile::query()->forContext($context)->value('email') ?: null;
    }
}
