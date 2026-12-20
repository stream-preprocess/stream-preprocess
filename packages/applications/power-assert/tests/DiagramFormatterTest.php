<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use function implode;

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
                    "\x00bar->buz\x000" => 'world',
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
                        'key' => "\x00bar->buz\x000",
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
                "\x00bar->buz\x000" => 'world',
            ],
        ]);
        $this->assertStringContainsString('$foo => "hello"', $fallback);
        $this->assertStringContainsString('bar->buz0 => "world"', $fallback);
    }
}
