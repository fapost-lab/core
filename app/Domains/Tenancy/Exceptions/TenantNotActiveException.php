<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Exceptions;

use RuntimeException;

final class TenantNotActiveException extends RuntimeException
{
    /**
     * @param  bool  $fromRequestHost  The request host named a tenant that is not active. The client gets a 404
     *                                 and nothing is broken, so it is not reported.
     */
    public function __construct(string $message = '', public readonly bool $fromRequestHost = false)
    {
        parent::__construct($message);
    }

    /**
     * The request host names a tenant that is suspended, pending or otherwise not served.
     */
    public static function forRequestHost(string $slug): self
    {
        return new self("Tenant [{$slug}] is not active.", fromRequestHost: true);
    }
}
