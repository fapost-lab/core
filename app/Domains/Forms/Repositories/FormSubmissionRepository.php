<?php

declare(strict_types=1);

namespace App\Domains\Forms\Repositories;

use App\Domains\Forms\Models\FormSubmission;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Writes the answers of accepted submissions, and reads them back for a form's export.
 */
final readonly class FormSubmissionRepository
{
    /**
     * @param  ConnectionResolverInterface  $db  asked for the default connection at the moment of use, never captured
     */
    public function __construct(private ConnectionResolverInterface $db)
    {
    }

    /**
     * Stores one accepted submission on the current connection, so a caller's transaction takes it back with the rest.
     * The submission id is unique: a second record of the same one stores nothing (`ON CONFLICT DO NOTHING`, which
     * leaves a Postgres transaction usable).
     *
     * @param  array<array-key, mixed>  $answers  by field id, as the validator accepted them
     */
    public function record(
        string $tenantId,
        string $submissionId,
        string $formId,
        int $formVersion,
        string $contactId,
        array $answers,
        CarbonImmutable $submittedAt,
    ): void {
        $this->db->connection()->table('form_submissions')->insertOrIgnore([
            'id'            => mb_strtolower((string) Str::ulid()->toRfc4122()),
            'tenant_id'     => $tenantId,
            'submission_id' => $submissionId,
            'form_id'       => $formId,
            'form_version'  => $formVersion,
            'contact_id'    => $contactId,
            'answers'       => [] === $answers ? '{}' : json_encode($answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'submitted_at'  => $submittedAt->toDateTimeString('microsecond'),
        ]);
    }

    /**
     * The form's submissions, oldest first, read a chunk at a time by keyset on (`submitted_at`, `id`) so memory stays
     * flat however many there are. Bounded by tenant and form.
     *
     * @return Generator<int, FormSubmission>
     */
    public function eachForForm(string $tenantId, string $formId, int $chunkSize = 500): Generator
    {
        $afterAt = null;
        $afterId = null;

        do {
            $query = FormSubmission::query()
                ->where('tenant_id', $tenantId)
                ->where('form_id', $formId)
                ->orderBy('submitted_at')
                ->orderBy('id')
                ->limit($chunkSize);

            if (null !== $afterAt && null !== $afterId) {
                $query->where(static function (Builder $where) use ($afterAt, $afterId): void {
                    $where->where('submitted_at', '>', $afterAt)
                        ->orWhere(static function (Builder $tie) use ($afterAt, $afterId): void {
                            $tie->where('submitted_at', '=', $afterAt)->where('id', '>', $afterId);
                        });
                });
            }

            $chunk = $query->get();

            foreach ($chunk as $submission) {
                yield $submission;
            }

            $last = $chunk->last();

            if (null !== $last) {
                $afterAt = $last->submitted_at->toDateTimeString('microsecond');
                $afterId = $last->id;
            }
        } while ($chunk->count() === $chunkSize);
    }
}
