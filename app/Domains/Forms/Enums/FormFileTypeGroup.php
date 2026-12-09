<?php

declare(strict_types=1);

namespace App\Domains\Forms\Enums;

/**
 * A group of file types an author lets a form's file field accept. The MIME types of each group are the platform's
 * (`forms.uploads.groups`, a subset of `media.allowed_mime_types`), so an author only narrows what the platform allows.
 *
 * A case is never renamed or removed: the name is stored in the schema's `accept` constraint, and snapshots are
 * immutable.
 */
enum FormFileTypeGroup: string
{
    case Images    = 'images';
    case Documents = 'documents';
    case Audio     = 'audio';
    case Video     = 'video';

    /**
     * The groups a file field accepts when its author names none.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [self::Images, self::Documents];
    }
}
