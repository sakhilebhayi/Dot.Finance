<?php

namespace App\Support\Tax;

/**
 * The one check on the business's own VAT number, used wherever it is typed in (Business profile and Tax profile).
 * A South African VAT registration number is ten digits and starts with 4. Other countries are held to a plain shape
 * (letters and digits) because no rule pack for them says more.
 */
final class VatNumber
{
    public const ZA_MESSAGE = 'A South African VAT number is 10 digits and starts with 4. Enter digits only (spaces are fine).';

    public const OTHER_MESSAGE = 'A VAT number is 4 to 20 letters and digits.';

    /** Spaces and hyphens removed; null when nothing is left. */
    public static function normalise(?string $value): ?string
    {
        $clean = preg_replace('/[\s\-]+/', '', (string) $value);

        return $clean === '' || $clean === null ? null : strtoupper($clean);
    }

    public static function isValid(string $normalised, string $jurisdiction = 'ZA'): bool
    {
        return $jurisdiction === 'ZA'
            ? preg_match('/^4\d{9}$/', $normalised) === 1
            : preg_match('/^[A-Z0-9]{4,20}$/', $normalised) === 1;
    }

    public static function message(string $jurisdiction = 'ZA'): string
    {
        return $jurisdiction === 'ZA' ? self::ZA_MESSAGE : self::OTHER_MESSAGE;
    }
}
