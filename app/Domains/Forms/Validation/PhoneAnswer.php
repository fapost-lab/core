<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * A phone answer read through libphonenumber, the way an `input` node reads one: a number given with its `+` prefix
 * is parsed on its own and, when the field names a `country`, must belong to it; a number without the prefix is
 * parsed against the field's `country` and is invalid without one (a form has no assistant's country list to fall
 * back on). A valid number is stored in E.164.
 *
 * The parse repeats what Flow's `InputValidator` does for a phone on purpose: Forms may not depend on Flow
 * (`FormsBoundariesTest`), and the form differs in having no country list. A change to how phones are read belongs in
 * both places until a shared reader outside Flow exists.
 */
final class PhoneAnswer
{
    /**
     * @param  string|null  $country  ISO 3166-1 alpha-2 region the number must belong to, or null for any
     *
     * @return string|null the number in E.164, or null when it is not a valid phone number
     */
    public static function toE164(string $raw, ?string $country): ?string
    {
        $raw = mb_trim($raw);

        if ('' === $raw) {
            return null;
        }

        $international = str_starts_with($raw, '+');

        if (!$international && null === $country) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($raw, $international ? null : $country);
        } catch (NumberParseException) {
            return null;
        }

        if (!$util->isValidNumber($number)) {
            return null;
        }

        if (null !== $country && $util->getRegionCodeForNumber($number) !== $country) {
            return null;
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }
}
