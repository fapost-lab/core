<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use RuntimeException;

/**
 * A form schema the server cannot check answers against: no field list, a field of an unknown type, an unsafe or
 * repeated field id, a select without options, an invalid pattern. Answers are never accepted against such a schema,
 * so a schema the editor got wrong fails loudly instead of letting every answer through.
 */
final class InvalidFormSchemaException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('Invalid form schema: ' . $reason);
    }
}
