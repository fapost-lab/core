<?php

declare(strict_types=1);

namespace App\Domains\Flow\Handlers;

use App\Domains\Flow\State\Exceptions\ContactlessSessionException;
use App\Domains\Flow\State\Exceptions\ReservedContactPathException;
use App\Domains\Flow\State\Exceptions\StructuralPathConflictException;
use App\Domains\Flow\State\Variables\VariableType;
use Fapost\Foundation\DTO\NodeExecutionContext;
use Fapost\Foundation\Flow\Contracts\ContactWriterInterface;
use InvalidArgumentException;

/**
 * `form@2` — `form@1` plus the profile field mapping: on a submission each answer whose form field is named in
 * `contact_mapping` is written to the contact through {@see ContactWriterInterface}, then the node leaves by
 * `submitted` as before.
 *
 * What is written: an answer that is absent, null, an empty (or blank) string or an empty list is skipped, so an
 * optional field left empty never erases the profile; an object-shaped answer (what a file or location field will
 * carry) is skipped too, as files need the media pipeline. A list goes to an array variable of the contact element by
 * element (the writer appends), and to any other variable as one value. `contact.is_authenticated` and
 * `contact.language` are refused — the contact who fills the form must not set their own authentication flag — and
 * validation flags them.
 *
 * A target that cannot be written (reserved, a leaf where a group is, no contact) is logged — the field, the target and
 * the reason, never the answer — and skipped; the other fields are still written and the node still leaves by
 * `submitted`. Any other failure propagates and the step is retried: a replace-write repeats harmlessly, an append to
 * an array variable repeats the elements like any `input` node does.
 */
final class FormV2NodeHandler extends AbstractFormNodeHandler
{
    /**
     * Columns of the contact that a form never sets.
     */
    private const array REFUSED_TARGETS = ['contact.is_authenticated', 'contact.language'];

    public function version(): int
    {
        return 2;
    }

    protected function refusesContactTarget(string $target): bool
    {
        return in_array($target, self::REFUSED_TARGETS, true);
    }

    protected function applyContactMapping(array $config, array $answers, NodeExecutionContext $context): ?int
    {
        $mapping = $config[self::CONFIG_CONTACT_MAPPING] ?? null;

        if (! is_array($mapping) || [] === $mapping) {
            return 0;
        }

        $writer = $context->contactWriter;

        if (! $writer instanceof ContactWriterInterface) {
            $this->skipped($context, '', '', 'no_contact_writer');

            return 0;
        }

        $written = 0;

        foreach ($mapping as $fieldId => $target) {
            $fieldId = (string) $fieldId;

            if (! is_string($target) || 1 !== preg_match(self::CONTACT_TARGET_PATTERN, $target)) {
                $this->skipped($context, $fieldId, '', 'target_invalid');

                continue;
            }

            if ($this->refusesContactTarget($target)) {
                $this->skipped($context, $fieldId, $target, 'target_refused');

                continue;
            }

            $value = $answers[$fieldId] ?? null;

            // A file answer is a list of descriptors: a profile field holding one would keep the file past the contact's
            // erasure of it. Publishing refuses the mapping; a flow published before the field was added is skipped here.
            if ($this->isFileAnswer($value)) {
                $this->skipped($context, $fieldId, $target, 'file_answer');

                continue;
            }

            if (! $this->isWritable($value)) {
                continue;
            }

            try {
                $this->write($writer, $target, $value);
                ++$written;
            } catch (ReservedContactPathException | StructuralPathConflictException | ContactlessSessionException | InvalidArgumentException $exception) {
                $this->skipped($context, $fieldId, $target, $exception::class);
            }
        }

        return $written;
    }

    /**
     * Whether the answer is a file field's: a list whose elements are file descriptors.
     */
    private function isFileAnswer(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && [] !== $value
            && array_reduce($value, static fn (bool $all, mixed $element): bool => $all && is_array($element) && array_key_exists('media_file_id', $element), true);
    }

    /**
     * A scalar that holds something, or a non-empty list. Everything else — null, blank text, an empty list, an object —
     * leaves the profile as it is.
     */
    private function isWritable(mixed $value): bool
    {
        return match (true) {
            is_string($value) => '' !== mb_trim($value),
            is_array($value)  => [] !== $value && array_is_list($value),
            default           => is_int($value) || is_float($value) || is_bool($value),
        };
    }

    /**
     * A list goes to an array variable of the contact element by element, as `input` does; anything else in one write.
     */
    private function write(ContactWriterInterface $writer, string $target, mixed $value): void
    {
        if (is_array($value) && $this->isArrayVariable($target)) {
            foreach ($value as $element) {
                if ($this->isWritable($element) && ! is_array($element)) {
                    $writer->write($target, $element);
                }
            }

            return;
        }

        $writer->write($target, $value);
    }

    private function isArrayVariable(string $target): bool
    {
        $segments = explode('.', $target);

        return 3 === count($segments)
            ? VariableType::Array === $this->schemas->get('contact', $segments[1], $segments[2])
            : VariableType::Array === $this->schemas->get('contact', null, $segments[1]);
    }

    /**
     * The skip is logged without the answer: only where it was meant to go and why it did not.
     */
    private function skipped(NodeExecutionContext $context, string $field, string $target, string $reason): void
    {
        $this->logger->warning('flow.form.contact_mapping_skipped', [
            'tenant_id'  => $context->tenantId,
            'session_id' => $context->sessionId,
            'node_id'    => $context->nodeId,
            'field'      => $field,
            'target'     => $target,
            'reason'     => $reason,
        ]);
    }
}
