<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use StreamPreprocess\Pipeline\PathPatternInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;

/**
 * Registers {@see AstMiddleware} and {@see AstTransformer} together with ordering
 * suitable for shared AST consumers.
 *
 * The transformer runs before {@see Priority::Macro} so all downstream transformers
 * receive the shared {@see AstDocument}. The middleware runs inside outer middleware
 * (such as caches) so they observe the flushed stream after rendering.
 */
final readonly class AstBridge
{
    public const int MIDDLEWARE_PRIORITY = 1000;

    public const int TRANSFORM_PRIORITY = -1000;

    public static function register(
        Pipeline $pipeline,
        ?PathPatternInterface $pattern = null,
        int|Priority $middlewarePriority = self::MIDDLEWARE_PRIORITY,
        int|Priority $transformPriority = self::TRANSFORM_PRIORITY,
    ): Pipeline {
        $resolvedPattern = $pattern ?? Pattern::ext('php');
        $pipeline
            ->middleware(new AstMiddleware(), $middlewarePriority, $resolvedPattern)
            ->transform(new AstTransformer(), $transformPriority, $resolvedPattern);

        return $pipeline;
    }

    public static function registerGlobal(
        ?PathPatternInterface $pattern = null,
        int|Priority $middlewarePriority = self::MIDDLEWARE_PRIORITY,
        int|Priority $transformPriority = self::TRANSFORM_PRIORITY,
    ): void {
        $resolvedPattern = $pattern ?? Pattern::ext('php');
        Pipe::middleware(new AstMiddleware(), $middlewarePriority, $resolvedPattern);
        Pipe::transform(new AstTransformer(), $transformPriority, $resolvedPattern);
    }
}
