<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use StreamPreprocess\Pipeline\PathPatternInterface;
use function realpath;
use function stream_resolve_include_path;

/** @internal */
final readonly class MutantPattern implements PathPatternInterface
{
    public function __construct(private string $originalPath)
    {
    }

    public function matches(string $path): bool
    {
        if ($path === $this->originalPath || realpath($path) === $this->originalPath) {
            return true;
        }
        $resolved = stream_resolve_include_path($path);

        return $resolved !== false && realpath($resolved) === $this->originalPath;
    }
}
