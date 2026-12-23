<?php

declare(strict_types=1);

final class Calculator
{
    public function addOne(int $value): int
    {
        return $value + 1;
    }

    public function subtractOne(int $value): int
    {
        return $value - 1;
    }
}
