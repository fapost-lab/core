<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * A constraint a field may carry under `validation`, named as an `input` node names the same constraint. Which
 * constraints a type reads is {@see FormFieldType::constraints()}; the rules they turn into are
 * {@see FormField::rules()}.
 *
 * A case is never renamed or removed: snapshots are immutable, and a link sent under an old version is still read
 * against the constraint names it was saved with.
 */
enum FormFieldConstraint: string
{
    case MinLength   = 'min_length';
    case MaxLength   = 'max_length';
    case Pattern     = 'pattern';
    case Min         = 'min';
    case Max         = 'max';
    case IntegerOnly = 'integer_only';
    case Country     = 'country';
    case MaxFiles    = 'max_files';
    case MaxSizeMb   = 'max_size_mb';
    case Accept      = 'accept';

    public function kind(): FormConstraintKind
    {
        return match ($this) {
            self::MinLength, self::MaxLength,
            self::MaxFiles, self::MaxSizeMb => FormConstraintKind::Count,
            self::Pattern                   => FormConstraintKind::Pattern,
            self::Min, self::Max            => FormConstraintKind::Number,
            self::IntegerOnly               => FormConstraintKind::Flag,
            self::Country                   => FormConstraintKind::Country,
            self::Accept                    => FormConstraintKind::TypeGroups,
        };
    }
}
