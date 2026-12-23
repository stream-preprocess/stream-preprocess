<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CalculatorTest extends TestCase
{
    public function testAddOne(): void
    {
        require_once realpath(__DIR__ . '/../src/Calculator.php');
        self::assertGreaterThan(0, $GLOBALS['fixture_pipeline_reads']);
        self::assertContains($GLOBALS['fixture_ast_operator'], ['plus', 'minus']);
        $calculator = new Calculator();
        self::assertSame(3, $calculator->addOne(2));
        self::assertSame(1, $calculator->subtractOne(2));
    }
}
