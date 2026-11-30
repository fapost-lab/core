<?php

declare(strict_types=1);

namespace App\Domains\Media\Support;

use Illuminate\Support\Str;

/**
 * Finds the media files a stored JSON value points at: every string under a `media_file_id` key, at any depth, that is
 * a UUID. A message's `media`, a flow session's `state` and a history entry's `new_value` all name their files this
 * way, so one walk serves the erasure of each.
 */
final class MediaFileIdScanner
{
    private const string KEY = 'media_file_id';

    /**
     * @return list<string> the distinct ids, lower-cased, in the order found
     */
    public static function fromJson(mixed $json): array
    {
        if (is_string($json)) {
            $json = json_decode($json, true);
        }

        $found = [];

        self::walk($json, $found);

        return array_keys($found);
    }

    /**
     * @param  array<string, true>  $found
     */
    private static function walk(mixed $value, array &$found): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (self::KEY === $key && is_string($item) && Str::isUuid($item)) {
                $found[mb_strtolower($item)] = true;

                continue;
            }

            self::walk($item, $found);
        }
    }
}
