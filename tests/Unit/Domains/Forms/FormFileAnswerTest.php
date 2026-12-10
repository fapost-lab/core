<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Forms;

use App\Domains\Forms\DTOs\FormFileAnswer;
use PHPUnit\Framework\TestCase;

final class FormFileAnswerTest extends TestCase
{
    public function test_a_stored_descriptor_round_trips(): void
    {
        $file = FormFileAnswer::fromArray($this->stored());

        $this->assertInstanceOf(FormFileAnswer::class, $file);
        $this->assertSame($this->stored(), $file->toArray());
    }

    public function test_the_entry_value_and_the_media_descriptor_keep_their_shapes(): void
    {
        $file = FormFileAnswer::fromArray($this->stored());

        $this->assertNotNull($file);
        $this->assertSame(['media_file_id' => 'm-1', 'name' => 'cv.pdf', 'size' => 99], $file->entryValue());
        $this->assertSame(
            ['media_file_id' => 'm-1', 'kind' => 'document', 'mime' => 'application/pdf', 'file_name' => 'cv.pdf', 'size' => 99, 'status' => 'ready'],
            $file->mediaDescriptor(),
        );
    }

    public function test_what_a_descriptor_lacks_falls_back_per_output(): void
    {
        $file = FormFileAnswer::fromArray(['media_file_id' => 'm-2']);

        $this->assertNotNull($file);
        $this->assertSame(['media_file_id' => 'm-2', 'name' => '', 'size' => 0], $file->entryValue());
        $this->assertSame(
            ['media_file_id' => 'm-2', 'kind' => 'document', 'mime' => null, 'file_name' => null, 'size' => null, 'status' => 'ready'],
            $file->mediaDescriptor(),
        );
    }

    public function test_a_value_without_a_string_media_file_id_is_not_a_descriptor(): void
    {
        $this->assertNull(FormFileAnswer::fromArray('m-1'));
        $this->assertNull(FormFileAnswer::fromArray(['name' => 'a']));
        $this->assertNull(FormFileAnswer::fromArray(['media_file_id' => 7]));
    }

    public function test_a_list_skips_what_is_not_a_descriptor(): void
    {
        $files = FormFileAnswer::listFrom([$this->stored(), 'junk', ['media_file_id' => 5], ['media_file_id' => 'm-3']]);

        $this->assertSame(['m-1', 'm-3'], array_map(static fn (FormFileAnswer $file): string => $file->mediaFileId, $files));
        $this->assertSame([], FormFileAnswer::listFrom(null));
        $this->assertSame([], FormFileAnswer::listFrom('x'));
    }

    public function test_a_file_answer_is_a_non_empty_list_of_elements_naming_a_media_file(): void
    {
        $this->assertTrue(FormFileAnswer::isAnswer([$this->stored()]));
        $this->assertTrue(FormFileAnswer::isAnswer([['media_file_id' => 5]]));
        $this->assertFalse(FormFileAnswer::isAnswer([]));
        $this->assertFalse(FormFileAnswer::isAnswer(['music', 'chess']));
        $this->assertFalse(FormFileAnswer::isAnswer([$this->stored(), 'x']));
        $this->assertFalse(FormFileAnswer::isAnswer(['a' => $this->stored()]));
        $this->assertFalse(FormFileAnswer::isAnswer('m-1'));
    }
    /**
     * @return array{media_file_id: string, name: string, kind: string, mime_type: string, size: int}
     */
    private function stored(): array
    {
        return ['media_file_id' => 'm-1', 'name' => 'cv.pdf', 'kind' => 'document', 'mime_type' => 'application/pdf', 'size' => 99];
    }
}
