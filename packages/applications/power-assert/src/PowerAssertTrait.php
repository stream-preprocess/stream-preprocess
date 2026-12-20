<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use PHPUnit\Framework\Assert;

/**
 * Provides `$this->assert($expr, $message)` for PHPUnit test cases.
 *
 * Without preprocessing, behaves as a standard truthy assertion (`power-assert - power = assert`).
 * When preprocessed by {@see PowerAssertTransformer}, failures render a power-assert diagram.
 *
 * @phpstan-import-type assert_metadata from DiagramFormatter
 */
trait PowerAssertTrait
{
    /**
     * @param array<string, mixed> $captured
     * @phpstan-param assert_metadata|null $metadata
     */
    protected function assert(
        mixed $condition,
        string $message = '',
        array $captured = [],
        ?array $metadata = null,
    ): void {
        if ((bool)$condition) {
            Assert::assertThat(true, Assert::isTrue());

            return;
        }

        Assert::fail(DiagramFormatter::format($condition, $message, $captured, $metadata));
    }
}
