<?php

declare(strict_types=1);

namespace App\Domains\Solution\DTO;

use App\Domains\Solution\Enums\SolutionBootPhase;
use Throwable;

/**
 * Why an installed Solution did not boot in this process. The exception is kept for the report only; screens and
 * commands show the phase, the class and the shortened message, never a trace.
 */
final readonly class SolutionBootFailure
{
    public const int MESSAGE_LIMIT = 500;

    public string $exceptionClass;

    public string $message;

    public function __construct(
        public string $solutionId,
        public SolutionBootPhase $phase,
        public Throwable $exception,
    ) {
        $this->exceptionClass = $exception::class;
        $this->message        = mb_strimwidth($exception->getMessage(), 0, self::MESSAGE_LIMIT, '…');
    }
}
