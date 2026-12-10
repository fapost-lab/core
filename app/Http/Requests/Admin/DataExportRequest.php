<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domains\Staff\Models\User;
use App\Infrastructure\DataExport\WorkspaceExports;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Anything on the export page: allowed to an administrator of the workspace and to no one else. The platform support
 * user holds the administrator role but is not an administrator of the workspace, and the gate's `before` would let
 * it through; the staff domain's answer (via {@see WorkspaceExports::mayManage()}) does not.
 */
final class DataExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && app(WorkspaceExports::class)->mayManage((string) $user->getKey());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
