<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Enums\FormFileTypeGroup;

/**
 * What a form's file field may take, as the platform allows it (`config/forms.php`, `uploads`) narrowed by the
 * author's constraints on the field (`max_files`, `max_size_mb`, `accept`). An author only narrows: a value above the
 * platform's is capped, and the platform's own values are capped by hard ceilings no setting can raise (a file by the
 * request body limit of the web server, files per field by what a transcript entry is meant to carry).
 *
 * Built once per scope from the configuration by the service provider and injected, so the schema's answer check and
 * the upload path share one instance and never disagree about a limit. The provider reads the configuration and hands
 * it to {@see fromConfig()}; the class itself never reaches for it.
 */
final readonly class FormUploadLimits
{
    /** The request body ceiling of the web server and PHP (`client_max_body_size`, `post_max_size`). */
    public const int HARD_MAX_FILE_BYTES = 32 * 1024 * 1024;

    public const int HARD_MAX_FILES = 10;

    private const int DEFAULT_MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const int DEFAULT_MAX_FILES = 5;

    private const int DEFAULT_BUDGET_BYTES = 50 * 1024 * 1024;

    /**
     * @param  array<string, mixed>  $config  the `forms.uploads` section
     * @param  list<string>          $mediaMimeTypes  `media.allowed_mime_types`: no group may reach beyond it
     */
    public function __construct(private array $config, private array $mediaMimeTypes)
    {
    }

    /**
     * The limits from the configuration values the provider reads, each tolerated when missing or malformed.
     *
     * @param  mixed  $config  the `forms.uploads` section
     * @param  mixed  $media  `media.allowed_mime_types`
     */
    public static function fromConfig(mixed $config, mixed $media): self
    {
        return new self(
            is_array($config) ? $config : [],
            is_array($media) ? array_values(array_filter($media, 'is_string')) : [],
        );
    }

    /**
     * Files one field takes: the platform's number, or the author's when lower.
     *
     * @param  array<string, mixed>  $validation  the field's validation constraints
     */
    public function maxFiles(array $validation): int
    {
        $platform = min(self::HARD_MAX_FILES, max(1, $this->int('max_files_per_field', self::DEFAULT_MAX_FILES)));

        return $this->narrowed($platform, $validation['max_files'] ?? null);
    }

    /**
     * The size one file may have, in bytes: the platform's, or the author's `max_size_mb` when lower.
     *
     * @param  array<string, mixed>  $validation
     */
    public function maxFileBytes(array $validation): int
    {
        $platform = min(self::HARD_MAX_FILE_BYTES, max(1, $this->int('max_file_bytes', self::DEFAULT_MAX_FILE_BYTES)));
        $author   = $validation['max_size_mb'] ?? null;

        return is_int($author) && $author >= 1 ? min($platform, $author * 1024 * 1024) : $platform;
    }

    /**
     * The bytes one link may upload in all, replaced files included, so a leaked link cannot fill the tenant's storage.
     */
    public function budgetBytes(): int
    {
        return max(1, $this->int('budget_bytes', self::DEFAULT_BUDGET_BYTES));
    }

    /**
     * The MIME types the field accepts: those of its `accept` groups (images and documents when it names none), within
     * what the media library allows at all.
     *
     * @param  array<string, mixed>  $validation
     *
     * @return list<string>
     */
    public function acceptedMimeTypes(array $validation): array
    {
        $groups = $this->config['groups'] ?? [];
        $groups = is_array($groups) ? $groups : [];
        $mimes  = [];

        foreach ($this->groupsOf($validation) as $group) {
            $list = $groups[$group->value] ?? [];

            foreach (is_array($list) ? $list : [] as $mime) {
                if (is_string($mime) && in_array($mime, $this->mediaMimeTypes, true)) {
                    $mimes[$mime] = true;
                }
            }
        }

        return array_keys($mimes);
    }

    /**
     * @param  array<string, mixed>  $validation
     *
     * @return list<FormFileTypeGroup>
     */
    public function groupsOf(array $validation): array
    {
        $accept = $validation['accept'] ?? null;
        $groups = [];

        foreach (is_array($accept) ? $accept : [] as $name) {
            $group = is_string($name) ? FormFileTypeGroup::tryFrom($name) : null;

            if (null !== $group) {
                $groups[$group->value] = $group;
            }
        }

        return [] === $groups ? FormFileTypeGroup::defaults() : array_values($groups);
    }

    private function narrowed(int $platform, mixed $author): int
    {
        return is_int($author) && $author >= 1 ? min($platform, $author) : $platform;
    }

    private function int(string $key, int $default): int
    {
        $value = $this->config[$key] ?? null;

        return is_int($value) ? $value : $default;
    }
}
