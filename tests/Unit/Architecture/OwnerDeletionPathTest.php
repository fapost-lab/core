<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * A contact, an assistant or a channel is deleted only by the service that also starts the erasure of its data
 * (`ContactService`, `StaffAssistantService`, `AssistantChannelService`), and by the cascade in `Assistant::booted()`
 * that those services trigger. A deletion anywhere else would leave the owner's conversations, files, sessions and
 * logs behind with nothing to remove them.
 *
 * PHPat selects classes by their dependencies, not method calls, so it cannot say "only these classes call
 * `delete()` on this model"; this scans the source instead. The patterns are the ways the code deletes a model today:
 * a model name followed by a delete in the same statement (`Channel::query()->where(...)->delete()`,
 * `Contact::destroy()`), a variable named after the model (`$contact->delete()`), a relation (`->channels()->delete()`)
 * and a raw table (`DB::table('contacts')->delete()`). It is a net, not a proof: a model held in a variable with an
 * unrelated name is not seen, which review and the erasure tests still have to catch.
 */
final class OwnerDeletionPathTest extends TestCase
{
    /** Files allowed to delete an owner, relative to `app/`. */
    private const array ALLOWED = [
        'Domains/Contact/Services/ContactService.php',
        'Domains/Assistant/Services/StaffAssistantService.php',
        'Domains/Channels/Services/AssistantChannelService.php',
        'Domains/Assistant/Models/Assistant.php',
    ];

    private const array PATTERNS = [
        '/\b(?:Contact|Assistant|Channel)::(?!destroy)[^;]*?->(?:delete|forceDelete)\(\)/s',
        '/\b(?:Contact|Assistant|Channel)::destroy\(/',
        '/\$\w*(?:contact|assistant|channel)\w*->(?:delete|forceDelete)\(\)/i',
        '/->(?:contacts|assistants|channels)\(\)(?:->\w+\([^;]*?\))*?->(?:delete|forceDelete)\(\)/s',
        '/table\(\s*[\'"](?:contacts|assistants|channels)[\'"]\s*\)[^;]*?->delete\(\)/s',
    ];

    public function test_owners_are_deleted_only_where_the_erasure_is_started(): void
    {
        $offenders = [];
        $base      = app_path() . DIRECTORY_SEPARATOR;
        $iterator  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', mb_substr($file->getPathname(), mb_strlen($base)));

            if ('php' !== $file->getExtension() || in_array($relative, self::ALLOWED, true)) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            foreach (self::PATTERNS as $pattern) {
                if (1 === preg_match($pattern, $source, $match)) {
                    $offenders[] = $relative . ': ' . mb_trim((string) preg_replace('/\s+/', ' ', $match[0]));
                }
            }
        }

        $this->assertSame([], $offenders, 'Delete a contact, assistant or channel through its service, which starts the erasure of its data.');
    }

    public function test_the_allowed_files_still_delete_so_the_list_is_not_stale(): void
    {
        foreach (array_slice(self::ALLOWED, 0, 3) as $relative) {
            $source = (string) file_get_contents(app_path($relative));

            $this->assertMatchesRegularExpression('/->delete\(\)/', $source, "{$relative} no longer deletes an owner: drop it from the list.");
        }
    }

    public function test_the_patterns_see_a_deletion_written_each_way(): void
    {
        $samples = [
            'Channel::query()->where(\'id\', $id)->delete();',
            'Contact::destroy($ids);',
            '$contact->delete();',
            '$assistant->channels()->delete();',
            'DB::table(\'contacts\')->where(\'x\', 1)->delete();',
        ];

        foreach ($samples as $sample) {
            $seen = false;

            foreach (self::PATTERNS as $pattern) {
                $seen = $seen || 1 === preg_match($pattern, $sample);
            }

            $this->assertTrue($seen, "The scan would miss: {$sample}");
        }
    }
}
