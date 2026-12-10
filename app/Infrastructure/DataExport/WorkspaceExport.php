<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use App\Infrastructure\DataExport\Enums\ExportStatus;
use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;

/**
 * One export of the workspace's data. It holds who asked and when, where the archive is, how big it is and what it
 * counted, and on failure only a class name or a code — never a message.
 *
 * @property string                     $id
 * @property string                     $tenant_id
 * @property string|null                $requested_by
 * @property string                     $requested_by_email
 * @property ExportStatus               $status
 * @property \Illuminate\Support\Carbon $requested_at
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon $deadline_at
 * @property string|null                $path
 * @property int|null                   $size_bytes
 * @property array<string, mixed>|null  $counts
 * @property string|null                $failure
 * @property int                        $attempts
 * @property \Illuminate\Support\Carbon|null $lease_until
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
final class WorkspaceExport extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var string */
    protected $table = 'workspace_exports';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'requested_by',
        'requested_by_email',
        'status',
        'requested_at',
        'started_at',
        'finished_at',
        'expires_at',
        'deadline_at',
        'path',
        'size_bytes',
        'counts',
        'failure',
        'attempts',
        'lease_until',
    ];

    /**
     * The object key of this export's archive on the installation's disk.
     */
    public static function objectKey(string $tenantId, string $exportId): string
    {
        return 'tenants/' . $tenantId . '/exports/' . $exportId . '.zip';
    }

    /**
     * Whether the archive can be downloaded now: ready and not past its expiry.
     */
    public function isDownloadable(): bool
    {
        return ExportStatus::Ready === $this->status
            && null !== $this->path
            && null !== $this->expires_at
            && $this->expires_at->isFuture();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status'       => ExportStatus::class,
            'requested_at' => 'datetime',
            'started_at'   => 'datetime',
            'finished_at'  => 'datetime',
            'expires_at'   => 'datetime',
            'deadline_at'  => 'datetime',
            'lease_until'  => 'datetime',
            'counts'       => 'array',
            'size_bytes'   => 'integer',
            'attempts'     => 'integer',
        ];
    }
}
