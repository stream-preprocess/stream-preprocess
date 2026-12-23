<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use Fiber;
use WeakMap;

/** @internal */
final class MutationScope
{
    private int $mainDepth = 0;

    /** @var WeakMap<object, int> */
    private WeakMap $fiberDepths;

    public function __construct()
    {
        $this->fiberDepths = new WeakMap();
    }

    public function enter(): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            ++$this->mainDepth;

            return;
        }
        $this->fiberDepths[$fiber] = ($this->fiberDepths[$fiber] ?? 0) + 1;
    }

    public function leave(): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            --$this->mainDepth;

            return;
        }
        $depth = $this->fiberDepths[$fiber] - 1;
        if ($depth === 0) {
            unset($this->fiberDepths[$fiber]);
        } else {
            $this->fiberDepths[$fiber] = $depth;
        }
    }

    public function active(): bool
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->mainDepth > 0 : ($this->fiberDepths[$fiber] ?? 0) > 0;
    }
}
