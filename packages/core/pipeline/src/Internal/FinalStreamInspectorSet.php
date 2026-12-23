<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Internal;

use Closure;
use StreamPreprocess\Pipeline\StreamRequest;

/**
 * Experimental per-runner final stream inspector registry.
 *
 * @internal
 * @phpstan-type registration array{observer: Closure(StreamRequest, FinalStreamContent): void, failure: Closure(StreamRequest): void}
 */
final class FinalStreamInspectorSet
{
    /** @phpstan-var list<registration> */
    private array $observers = [];

    /**
     * @param Closure(StreamRequest, FinalStreamContent): void $observer
     * @param Closure(StreamRequest): void $onFailure
     */
    public function register(Closure $observer, Closure $onFailure): void
    {
        $this->observers[] = [
            'observer' => $observer,
            'failure' => $onFailure,
        ];
    }

    /**
     * @phpstan-return list<registration>
     */
    public function snapshot(): array
    {
        return $this->observers;
    }
}
