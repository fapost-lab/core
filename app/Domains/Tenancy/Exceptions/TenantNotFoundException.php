<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Exceptions;

use RuntimeException;

final class TenantNotFoundException extends RuntimeException
{
    /**
     * @param  bool  $fromRequestHost  The request host named no servable tenant. Anyone can send any host, so
     *                                 this is the client's 404, not a fault of the installation: it is not reported.
     */
    public function __construct(string $message = '', public readonly bool $fromRequestHost = false)
    {
        parent::__construct($message);
    }

    public static function forId(string $id): self
    {
        return new self("Tenant with id [{$id}] not found.");
    }

    public static function forSlug(string $slug): self
    {
        return new self("Tenant with slug [{$slug}] not found.");
    }

    /**
     * The request host names no tenant, a reserved name, or a slug no tenant holds.
     */
    public static function forRequestHost(string $message): self
    {
        return new self($message, fromRequestHost: true);
    }
}
