<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

use App\Domains\Forms\Enums\FormLinkCheck;

/**
 * The result of verifying a form link token. The claims are present when the token is valid, and when it is expired:
 * a signed token that ran out still names its session, so a caller can tell whose language to refuse it in.
 */
final readonly class FormLinkVerification
{
    private function __construct(
        public FormLinkCheck $check,
        public ?FormLinkClaims $claims,
    ) {
    }

    public static function valid(FormLinkClaims $claims): self
    {
        return new self(FormLinkCheck::Valid, $claims);
    }

    /**
     * A token whose signature verified but whose lifetime is over. It stays refused ({@see isValid()} is false); the
     * claims are only for a caller that reads the contact's language for the refusal.
     */
    public static function expired(FormLinkClaims $claims): self
    {
        return new self(FormLinkCheck::Expired, $claims);
    }

    public static function refused(FormLinkCheck $check): self
    {
        return new self($check, null);
    }

    public function isValid(): bool
    {
        return FormLinkCheck::Valid === $this->check && null !== $this->claims;
    }
}
