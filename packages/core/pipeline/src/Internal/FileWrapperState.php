<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

/**
 * @internal
 */
final class FileWrapperState
{
    // Changes when Pipe replaces or clears its registered pipeline.
    public static int $generation = 0;

    public static bool $registered = false;

    // Native operations temporarily replace the registered wrapper.
    public static bool $active = false;
}
