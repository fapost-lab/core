<?php

declare(strict_types=1);

/**
 * Forms domain configuration.
 *
 * `uploads` is what a form's file field may take from a contact (spec `forms-data-collection`, `forms-file-field`).
 * A form's author only narrows these values per field; no setting here is raised past the ceilings of
 * `App\Domains\Forms\Validation\FormUploadLimits` (a file by the web server's request body limit, files per field by 10).
 */

return [
    'uploads' => [
        /*
        |----------------------------------------------------------------------
        | Limits
        |----------------------------------------------------------------------
        | max_file_bytes      — the largest file one upload may carry (hard cap 32 MB, the request body limit).
        | max_files_per_field — files one field may hold (hard max 10).
        | budget_bytes        — what one form link may upload in all, replaced files included: a leaked link
        |                       cannot fill the tenant's storage, the upload path being open to the link's holder.
        */
        'max_file_bytes'      => 10 * 1024 * 1024,
        'max_files_per_field' => 5,
        'budget_bytes'        => 50 * 1024 * 1024,

        /*
        |----------------------------------------------------------------------
        | Type groups
        |----------------------------------------------------------------------
        | The groups an author picks from for a field's `accept`; a field that names none accepts images and
        | documents. Every type is judged from the file's content (finfo), never its name or the client's
        | Content-Type, and must also be in `media.allowed_mime_types`. No archives, JSON, SVG or HTML: the
        | content comes from whoever holds the link and cannot be checked.
        */
        'groups' => [
            'images' => [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'image/heic',
                'image/heif',
            ],
            'documents' => [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/vnd.oasis.opendocument.text',
                'application/vnd.oasis.opendocument.spreadsheet',
                'application/vnd.oasis.opendocument.presentation',
                'application/rtf',
                'text/rtf',
                'text/plain',
                'text/csv',
            ],
            'audio' => [
                'audio/mpeg',
                'audio/ogg',
                'audio/wav',
                'audio/x-wav',
                'audio/mp4',
                'audio/x-m4a',
                'audio/aac',
                'audio/x-aac',
                'audio/flac',
                'audio/x-flac',
            ],
            'video' => [
                'video/mp4',
                'video/quicktime',
                'video/webm',
                'video/x-matroska',
                'video/x-msvideo',
                'video/3gpp',
            ],
        ],
    ],
];
