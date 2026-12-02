<?php

declare(strict_types=1);

namespace App\Domains\Forms\Contracts;

use App\Domains\Forms\DTOs\FormUsage;
use App\Domains\Forms\Models\Form;

/**
 * Who uses a form: the flows that send it and the sessions waiting for it. Forms owns the question and the flow runtime
 * answers it (Forms does not depend on Flow), so {@see \App\Domains\Forms\Services\FormAuthoringService} can refuse to
 * delete a form something still needs.
 */
interface FormUsageInterface
{
    public function usageOf(Form $form): FormUsage;
}
