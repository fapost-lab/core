<?php

declare(strict_types=1);

namespace App\Domains\Flow\Validation;

use App\Domains\Flow\DTOs\FlowValidationErrorDto;
use App\Domains\Flow\Handlers\FormNodeHandler;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Validation\FormFieldType;
use Illuminate\Support\Str;

/**
 * Checks that the form a `form` node names is a form the flow can send: a form of the flow's assistant.
 *
 * {@see FormNodeHandler::validate()} checks the shape of `form_id` only and never reads the database. A form that was
 * deleted since the node was set up, or that belongs to another assistant, would pass it and fail every run, so
 * validate and publish ask the forms of the flow's assistant (`form_unknown`). Forms are read only through the
 * assistant that owns them, so a missing form and another assistant's form are one error: the author of one assistant
 * never learns that an id is a form of another. Without a known assistant nothing is checked; an empty or malformed id
 * is left to the node's own check.
 *
 * The same read tells a form's file fields: a `contact_mapping` naming one is refused (`contact_mapping_file_field`),
 * because the uploaded file would be named by the contact's attributes and so outlive the contact's erasure, and a
 * profile field cannot hold a file anyway. Only a form of the assistant is read, so a foreign form reports `form_unknown`
 * and nothing about its fields.
 */
final readonly class FormReferenceChecker
{
    public const string CODE_UNKNOWN = 'form_unknown';

    public const string CODE_FILE_FIELD_MAPPED = 'contact_mapping_file_field';

    public function __construct(private FormRepository $forms)
    {
    }

    /**
     * @param  array<string, array<string, mixed>>  $nodeMap      the flow's nodes by id, annotations already removed
     * @param  string|null                          $assistantId  the assistant the flow belongs to; null checks nothing
     *
     * @return list<FlowValidationErrorDto>
     */
    public function check(array $nodeMap, ?string $assistantId): array
    {
        if (null === $assistantId) {
            return [];
        }

        $targets  = [];
        $mappings = [];

        foreach ($nodeMap as $nodeId => $node) {
            if (FormNodeHandler::TYPE !== ($node['type'] ?? null)) {
                continue;
            }

            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $formId = $config[FormNodeHandler::CONFIG_FORM_ID] ?? null;

            if (!is_string($formId) || !Str::isUuid(mb_trim($formId))) {
                continue; // the node's own validation reports an empty or malformed id
            }

            $targets[(string) $nodeId] = mb_strtolower(mb_trim($formId));

            $mapping = $config[FormNodeHandler::CONFIG_CONTACT_MAPPING] ?? null;

            if (is_array($mapping) && [] !== $mapping && !array_is_list($mapping)) {
                $mappings[(string) $nodeId] = $mapping;
            }
        }

        if ([] === $targets) {
            return [];
        }

        $known  = $this->forms->idsForAssistant(array_values(array_unique($targets)), $assistantId);
        $errors = [];

        foreach ($targets as $nodeId => $formId) {
            if (!in_array($formId, $known, true)) {
                $errors[] = new FlowValidationErrorDto(
                    path: "nodes.{$nodeId}.config." . FormNodeHandler::CONFIG_FORM_ID,
                    message: (string) __('builder.validation.form_unknown', ['form' => $formId]),
                    code: self::CODE_UNKNOWN,
                );

                continue;
            }

            if (isset($mappings[$nodeId])) {
                array_push($errors, ...$this->fileFieldMappingErrors($nodeId, $formId, $assistantId, $mappings[$nodeId]));
            }
        }

        return $errors;
    }

    /**
     * @param  array<array-key, mixed>  $mapping  the node's `contact_mapping`, form field id => profile field
     *
     * @return list<FlowValidationErrorDto>
     */
    private function fileFieldMappingErrors(string $nodeId, string $formId, string $assistantId, array $mapping): array
    {
        $form = $this->forms->findForAssistant($formId, $assistantId);

        if (null === $form) {
            return [];
        }

        $errors = [];

        foreach (array_filter($form->schema['fields'] ?? [], 'is_array') as $field) {
            $fieldId = (string) ($field['id'] ?? '');

            if (FormFieldType::File->value === ($field['type'] ?? null) && array_key_exists($fieldId, $mapping)) {
                $errors[] = new FlowValidationErrorDto(
                    path: "nodes.{$nodeId}.config." . FormNodeHandler::CONFIG_CONTACT_MAPPING . ".{$fieldId}",
                    message: (string) __('builder.node_issues.types.form.' . self::CODE_FILE_FIELD_MAPPED, ['field' => $fieldId]),
                    code: self::CODE_FILE_FIELD_MAPPED,
                );
            }
        }

        return $errors;
    }
}
