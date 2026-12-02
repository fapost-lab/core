<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use RuntimeException;

/**
 * A form schema the server cannot check answers against: no field list, a field of an unknown type, an unsafe or
 * repeated field id, a select without options or with a repeated option value, an invalid constraint. Answers are
 * never accepted against such a schema, so a schema the editor got wrong fails loudly instead of letting every answer
 * through.
 *
 * The message is English, for the log; {@see $error}, {@see $fieldIndex} and {@see $attribute} say what failed and
 * where, so the builder's form editor can show a translated message next to the field.
 */
final class InvalidFormSchemaException extends RuntimeException
{
    /**
     * @param  int|null     $fieldIndex the position of the failed field in `fields`; null for the list as a whole
     * @param  string|null  $attribute  the failed part of that field (`id`, `type`, `validation.min`, `options.2.value`)
     */
    public function __construct(
        string $message,
        public readonly FormSchemaError $error,
        public readonly ?int $fieldIndex = null,
        public readonly ?string $attribute = null,
    ) {
        parent::__construct('Invalid form schema: ' . $message);
    }

    public static function because(
        FormSchemaError $error,
        string $reason,
        ?int $fieldIndex = null,
        ?string $attribute = null,
    ): self {
        return new self($reason, $error, $fieldIndex, $attribute);
    }
}
