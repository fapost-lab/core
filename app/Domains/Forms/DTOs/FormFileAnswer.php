<?php

declare(strict_types=1);

namespace App\Domains\Forms\DTOs;

/**
 * One file in the answer to a form's file field, as the submission stores it: `{media_file_id, name, kind, mime_type,
 * size}`, a descriptor of a media file the contact attached, never a link (a signed URL expires). The claim that turns
 * upload handles into descriptors writes it ({@see toArray()}); everything that reads an answer back — the transcript
 * entry, the flow node, the export, the console thread — reads it here, so a stored answer has one parser and one set of
 * fallbacks.
 *
 * Reading is lenient about what a descriptor lacks (an answer outlives the code that wrote it) and strict about what
 * makes it one: a string `media_file_id`.
 */
final readonly class FormFileAnswer
{
    public function __construct(
        public string $mediaFileId,
        public ?string $name,
        public string $kind,
        public ?string $mimeType,
        public ?int $size,
    ) {
    }

    /**
     * The descriptor a stored element holds, or null when it is not one.
     */
    public static function fromArray(mixed $element): ?self
    {
        if (! is_array($element) || ! is_string($element['media_file_id'] ?? null)) {
            return null;
        }

        return new self(
            $element['media_file_id'],
            is_string($element['name'] ?? null) ? $element['name'] : null,
            is_string($element['kind'] ?? null) ? $element['kind'] : 'document',
            is_string($element['mime_type'] ?? null) ? $element['mime_type'] : null,
            is_int($element['size'] ?? null) ? $element['size'] : null,
        );
    }

    /**
     * The files an answer holds, in order; an element that is not a descriptor is skipped, and a value that is not a
     * list at all (an unanswered field) holds none.
     *
     * @return list<self>
     */
    public static function listFrom(mixed $answer): array
    {
        $files = [];

        foreach (is_array($answer) ? $answer : [] as $element) {
            $file = self::fromArray($element);

            if (null !== $file) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Whether a value is a file field's answer: a non-empty list whose every element names a `media_file_id`. Loose on
     * purpose — it guards what must never be taken for plain data (a profile field holding a file), so an element
     * that only looks like a descriptor is still one here.
     */
    public static function isAnswer(mixed $value): bool
    {
        if (! is_array($value) || [] === $value || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $element) {
            if (! is_array($element) || ! array_key_exists('media_file_id', $element)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stored shape.
     *
     * @return array{media_file_id: string, name: string, kind: string, mime_type: string|null, size: int|null}
     */
    public function toArray(): array
    {
        return [
            'media_file_id' => $this->mediaFileId,
            'name'          => $this->name ?? '',
            'kind'          => $this->kind,
            'mime_type'     => $this->mimeType,
            'size'          => $this->size,
        ];
    }

    /**
     * The file as a transcript entry's field value shows it: id, name and size, never a link.
     *
     * @return array{media_file_id: string, name: string, size: int}
     */
    public function entryValue(): array
    {
        return ['media_file_id' => $this->mediaFileId, 'name' => $this->name ?? '', 'size' => $this->size ?? 0];
    }

    /**
     * The file as a message's media descriptor, the shape the thread's attachments and the message eraser read.
     *
     * @return array{media_file_id: string, kind: string, mime: string|null, file_name: string|null, size: int|null, status: string}
     */
    public function mediaDescriptor(): array
    {
        return [
            'media_file_id' => $this->mediaFileId,
            'kind'          => $this->kind,
            'mime'          => $this->mimeType,
            'file_name'     => $this->name,
            'size'          => $this->size,
            'status'        => 'ready',
        ];
    }
}
