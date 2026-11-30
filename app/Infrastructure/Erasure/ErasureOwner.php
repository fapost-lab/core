<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Infrastructure\Erasure\Enums\ErasureOwnerType;

/**
 * The owner whose data an erasure removes: its type and bare id, nothing else about it.
 */
final readonly class ErasureOwner
{
    public function __construct(
        public ErasureOwnerType $type,
        public string $id,
    ) {
    }

    public static function contact(string $id): self
    {
        return new self(ErasureOwnerType::Contact, $id);
    }

    public static function assistant(string $id): self
    {
        return new self(ErasureOwnerType::Assistant, $id);
    }

    public static function channel(string $id): self
    {
        return new self(ErasureOwnerType::Channel, $id);
    }
}
