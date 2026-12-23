<?php

declare(strict_types=1);
use PHPUnit\Framework\TestCase;
final class CalculatorTest extends TestCase
{
    public function testArithmetic(): void
    {
        require_once __DIR__ . '/../src/Calculator.php';
        $calculator = new Calculator();
        self::assertSame(3, $calculator->addOne(2));
        self::assertSame(1, $calculator->subtractOne(2));
    }
}
