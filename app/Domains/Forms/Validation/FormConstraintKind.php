<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Enums\FormFileTypeGroup;

/**
 * What kind of value a field constraint holds. The kind decides both how the server checks a stored value and which
 * control the schema editor draws for it, so a new constraint of an existing kind needs no editor change.
 */
enum FormConstraintKind: string
{
    /** A whole number, zero or more: a length. */
    case Count = 'count';

    /** Any finite number. */
    case Number = 'number';

    /** A boolean switch. */
    case Flag = 'flag';

    /** A PCRE pattern with its delimiters, as `preg_match` takes it. */
    case Pattern = 'pattern';

    /** An ISO 3166-1 alpha-2 region code in capitals. */
    case Country = 'country';

    /** A list of file type group names ({@see FormFileTypeGroup}); an empty list names none. */
    case TypeGroups = 'type_groups';

    /**
     * Whether a stored value is of this kind. A value of the wrong kind makes the schema invalid rather than being
     * dropped, so a limit the author set is never silently lost.
     */
    public function accepts(mixed $value): bool
    {
        return match ($this) {
            self::Count      => is_int($value) && $value >= 0,
            self::Number     => is_int($value) || (is_float($value) && is_finite($value)),
            self::Flag       => is_bool($value),
            self::Pattern    => is_string($value) && '' !== $value && self::compiles($value),
            self::Country    => is_string($value) && 1 === preg_match('/^[A-Z]{2}$/', $value),
            self::TypeGroups => self::isGroupList($value),
        };
    }

    private static function isGroupList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $name) {
            if (!is_string($name) || null === FormFileTypeGroup::tryFrom($name)) {
                return false;
            }
        }

        return count($value) === count(array_unique($value));
    }

    /**
     * Whether `preg_match` accepts the pattern. Its compile warning is swallowed here rather than with `@`, which an
     * installed error handler may still report.
     */
    private static function compiles(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            return false !== preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }
    }
}
