<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Contact\Models\Contact;
use App\Domains\Forms\DTOs\FormFileAnswer;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormSubmission;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Repositories\FormSubmissionRepository;
use App\Domains\Forms\Validation\FormText;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

/**
 * Writes the answers a form collected as CSV, one row per accepted submission, oldest first.
 *
 * The columns are the fixed ones (when, who, which version) and then one per field: the fields of the newest version
 * in its order, then those only older versions had, newest first, so an answer to a field that was later removed is
 * not lost. A column is labelled by the newest version that has the field, in the tenant's base language. Which
 * language the fixed headers and the yes/no are written in is the caller's choice ({@see self::write()}).
 *
 * A cell that a spreadsheet would run as a formula (it starts with `=`, `+`, `-`, `@`, a tab or a carriage return) gets
 * a leading `'`; numbers are written as they are, so a negative one stays a number. Select values are the stored
 * option values, never translated. A file answer is written as the files' names joined by ", ", never as links.
 */
final readonly class FormAnswersExporter
{
    /** The first characters that make a spreadsheet take a text cell for a formula. */
    private const string FORMULA_STARTS = "=+-@\t\r";

    private const int CHUNK = 500;

    public function __construct(
        private FormSubmissionRepository $submissions,
        private FormRepository $forms,
    ) {
    }

    /**
     * Escapes one cell against formula injection.
     */
    public static function safeCell(string $cell): string
    {
        return '' !== $cell && str_contains(self::FORMULA_STARTS, $cell[0]) ? "'" . $cell : $cell;
    }

    public function filename(Form $form, string $date): string
    {
        $slug = mb_trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(Str::ascii($form->name))), '-');

        return sprintf('form-%s-answers-%s.csv', '' === $slug ? (string) $form->getKey() : $slug, $date);
    }

    /**
     * @param  resource  $stream
     * @param  array{submitted_at: string, contact_id: string, contact_name: string, form_version: string, yes: string, no: string}  $texts  the fixed headers and the yes/no, in the operator's language
     */
    public function write($stream, Form $form, string $baseLanguage, array $texts): void
    {
        fwrite($stream, "\u{FEFF}");

        $columns = $this->columns($form, $baseLanguage);

        $this->row($stream, [
            $texts['submitted_at'],
            $texts['contact_id'],
            $texts['contact_name'],
            $texts['form_version'],
            ...array_values($columns),
        ]);

        $tenantId = (string) $form->tenant_id;
        $chunks   = LazyCollection::make(fn () => $this->submissions->eachForForm($tenantId, (string) $form->getKey(), self::CHUNK))
            ->chunk(self::CHUNK);

        foreach ($chunks as $chunk) {
            $names = $this->contactNames($tenantId, $chunk->map(static fn (FormSubmission $row): string => $row->contact_id)->unique()->all());

            foreach ($chunk as $submission) {
                $cells = [
                    $submission->submitted_at->toIso8601String(),
                    $submission->contact_id,
                    $names[$submission->contact_id] ?? '',
                    (string) $submission->form_version,
                ];

                foreach (array_keys($columns) as $fieldId) {
                    $cells[] = $this->value($submission->answers[$fieldId] ?? null, $texts);
                }

                $this->row($stream, $cells);
            }
        }
    }

    /**
     * Field id => column label, in column order.
     *
     * @return array<string, string>
     */
    private function columns(Form $form, string $baseLanguage): array
    {
        $labels = [];

        $this->forms->versionsOf($form)
            ->each(function (FormVersion $version) use (&$labels, $baseLanguage): void {
                foreach ((array) ($version->schema['fields'] ?? []) as $field) {
                    $id = is_array($field) ? ($field['id'] ?? null) : null;

                    if (!is_string($id) || array_key_exists($id, $labels)) {
                        continue;
                    }

                    $label       = FormText::in($field['label'] ?? null, $baseLanguage, $baseLanguage);
                    $labels[$id] = '' === mb_trim($label) ? $id : $label;
                }
            });

        // The newest version came first, so its fields lead in its own order and older-only ones follow.
        return $labels;
    }

    /**
     * @param  list<string>  $contactIds
     *
     * @return array<string, string>
     */
    private function contactNames(string $tenantId, array $contactIds): array
    {
        $names = [];

        Contact::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $contactIds)
            ->get()
            ->each(static function (Contact $contact) use (&$names): void {
                $names[(string) $contact->getKey()] = $contact->displayName() ?? '';
            });

        return $names;
    }

    /**
     * @param  array{yes: string, no: string}  $texts
     */
    private function value(mixed $answer, array $texts): string|int|float
    {
        if (is_int($answer) || is_float($answer)) {
            return $answer;
        }

        if (is_bool($answer)) {
            return $answer ? $texts['yes'] : $texts['no'];
        }

        if (is_array($answer)) {
            return implode(', ', array_map(
                static function (mixed $item) use ($texts): string {
                    $file = FormFileAnswer::fromArray($item);

                    return match (true) {
                        is_bool($item)   => $item ? $texts['yes'] : $texts['no'],
                        is_scalar($item) => (string) $item,
                        // A file answer lists descriptors: the name only, never a link (signed URLs expire).
                        null !== $file => $file->name ?? '',
                        default        => (string) json_encode($item, JSON_UNESCAPED_UNICODE),
                    };
                },
                array_values($answer),
            ));
        }

        return is_string($answer) ? $answer : '';
    }

    /**
     * @param  resource  $stream
     * @param  list<string|int|float>  $cells
     */
    private function row($stream, array $cells): void
    {
        fputcsv(
            $stream,
            array_map(static fn (string|int|float $cell): string|int|float => is_string($cell) ? self::safeCell($cell) : $cell, $cells),
            ',',
            '"',
            '',
        );
    }
}
