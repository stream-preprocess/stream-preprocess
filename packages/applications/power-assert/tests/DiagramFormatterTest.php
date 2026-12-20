<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use function implode;
use function str_repeat;

#[CoversClass(DiagramFormatter::class)]
final class DiagramFormatterTest extends TestCase
{
    public function testFormatsPowerAssertDiagramWithVerticalConnectors(): void
    {
        $bar = new stdClass();
        $bar->buz = 'world';

        $output = DiagramFormatter::format(
            false,
            'message',
            [
                'foo' => 'hello',
                'bar' => $bar,
                DiagramFormatter::RESULT_VARIABLE => [
                    0 => 'world',
                ],
            ],
            [
                'expression' => '$foo === $bar->buz',
                'captures' => [
                    [
                        'column' => 0,
                        'kind' => 'var',
                        'key' => 'foo',
                    ],
                    [
                        'column' => 5,
                        'kind' => 'root',
                        'key' => 'root',
                    ],
                    [
                        'column' => 9,
                        'kind' => 'var',
                        'key' => 'bar',
                    ],
                    [
                        'column' => 15,
                        'kind' => 'expr',
                        'key' => 0,
                    ],
                ],
            ],
        );

        $expected = implode("\n", [
            'message',
            '',
            'assert($foo === $bar->buz)',
            '       |    |   |     |',
            '       |    |   |     "world"',
            '       |    |   stdClass{buz:"world"}',
            '       |    false',
            '       "hello"',
        ]);

        $this->assertSame($expected, $output);
    }

    public function testFormatsValuesAndFallbackWithoutMetadata(): void
    {
        $this->assertSame('null', DiagramFormatter::formatValue(null));
        $this->assertSame('true', DiagramFormatter::formatValue(true));
        $this->assertSame('false', DiagramFormatter::formatValue(false));
        $this->assertSame('42', DiagramFormatter::formatValue(42));
        $this->assertSame('[1,2,3]', DiagramFormatter::formatValue([1, 2, 3]));
        $this->assertSame('["a"=>1]', DiagramFormatter::formatValue([
            'a' => 1,
        ]));
        $this->assertSame('[[#Array#]]', DiagramFormatter::formatValue([[['deep']]]));

        $this->assertSame('plain message', DiagramFormatter::format(false, 'plain message'));
        $this->assertSame('Assertion failed: false', DiagramFormatter::format(false));

        $fallback = DiagramFormatter::format(false, 'ctx', [
            'foo' => 'hello',
            DiagramFormatter::RESULT_VARIABLE => [
                0 => 'world',
            ],
        ]);
        $this->assertStringContainsString('$foo => "hello"', $fallback);
        $this->assertStringContainsString('[0] => "world"', $fallback);
    }

    public function testAlignsMultibyteUtf8ValuesAndFallsBackOnMultilineExpressions(): void
    {
        $output = DiagramFormatter::format(
            false,
            '',
            [
                'a' => '日本語',
                'b' => 'x',
            ],
            [
                'expression' => '$a === $b',
                'captures' => [
                    [
                        'column' => 0,
                        'kind' => 'var',
                        'key' => 'a',
                    ],
                    [
                        'column' => 3,
                        'kind' => 'root',
                        'key' => 'root',
                    ],
                    [
                        'column' => 7,
                        'kind' => 'var',
                        'key' => 'b',
                    ],
                ],
            ],
        );

        $expected = implode("\n", [
            'assert($a === $b)',
            '       |  |   |',
            '       |  |   "x"',
            '       |  false',
            '       "日本語"',
        ]);
        $this->assertSame($expected, $output);

        // Multi-line expressions fall back cleanly without broken vertical bars.
        $multiline = DiagramFormatter::format(
            false,
            'multi',
            [
                'a' => [1, 2],
            ],
            [
                'expression' => "array_filter(\$a, function (\$x) {\n    return \$x > 0;\n}) === []",
                'captures' => [
                    [
                        'column' => 13,
                        'kind' => 'var',
                        'key' => 'a',
                    ],
                ],
            ],
        );
        $this->assertStringContainsString('multi', $multiline);
        $this->assertStringContainsString('$a => [1,2]', $multiline);
        $this->assertStringNotContainsString('|', $multiline);

        // Long UTF-8 string truncation never emits invalid UTF-8 or raw newlines.
        $longUtf8 = 'a' . str_repeat('あ', 40) . "\nline2";
        $formatted = DiagramFormatter::formatValue($longUtf8);
        $this->assertStringNotContainsString("\n", $formatted);
        $this->assertStringEndsWith('..."', $formatted);
    }
}
