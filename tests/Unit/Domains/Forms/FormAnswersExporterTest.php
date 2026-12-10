<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Forms;

use App\Domains\Forms\Services\FormAnswersExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormAnswersExporterTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cells(): array
    {
        return [
            'equals' => ['=1+1', "'=1+1"],
            'plus'   => ['+49 123', "'+49 123"],
            'minus'  => ['-2', "'-2"],
            'at'     => ['@SUM(A1)', "'@SUM(A1)"],
            'tab'    => ["\tx", "'\tx"],
            'cr'     => ["\rx", "'\rx"],
            'plain'  => ['hello=world', 'hello=world'],
            'empty'  => ['', ''],
            'quote'  => ["'=x", "'=x"],
        ];
    }

    #[DataProvider('cells')]
    public function test_a_cell_a_spreadsheet_would_run_as_a_formula_gets_a_leading_quote(string $cell, string $expected): void
    {
        $this->assertSame($expected, FormAnswersExporter::safeCell($cell));
    }
}
