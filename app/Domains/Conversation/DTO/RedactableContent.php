<?php

declare(strict_types=1);

namespace App\Domains\Conversation\DTO;

/**
 * The free text of a transcript message — the only parts a
 * {@see \App\Domains\Conversation\Contracts\MessageRedactorInterface} may change before the message is stored.
 */
final readonly class RedactableContent
{
    /**
     * @param  array<string, mixed>  $payload  Keyboards, callback data, location, contact card, captions.
     */
    public function __construct(
        public ?string $text,
        public array $payload,
    ) {
    }
}
