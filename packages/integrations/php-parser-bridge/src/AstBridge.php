<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use StreamPreprocess\Pipeline\PathPatternInterface;
use StreamPreprocess\Pipeline\Pattern\Ext;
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
 *
 * Omitting $pattern defaults to {@see Ext}('php'); passing null explicitly matches
 * all paths, consistent with {@see Pipeline} and {@see Pipe}.
 */
final readonly class AstBridge
{
    public const int MIDDLEWARE_PRIORITY = 1000;

    public const int TRANSFORM_PRIORITY = -1000;

    public static function register(
        Pipeline $pipeline,
        ?PathPatternInterface $pattern = new Ext('php'),
        int|Priority $middlewarePriority = self::MIDDLEWARE_PRIORITY,
        int|Priority $transformPriority = self::TRANSFORM_PRIORITY,
    ): Pipeline {
        $pipeline
            ->middleware(new AstMiddleware(), $middlewarePriority, $pattern)
            ->transform(new AstTransformer(), $transformPriority, $pattern);

        return $pipeline;
    }

    public static function registerGlobal(
        ?PathPatternInterface $pattern = new Ext('php'),
        int|Priority $middlewarePriority = self::MIDDLEWARE_PRIORITY,
        int|Priority $transformPriority = self::TRANSFORM_PRIORITY,
    ): void {
        Pipe::middleware(new AstMiddleware(), $middlewarePriority, $pattern);
        Pipe::transform(new AstTransformer(), $transformPriority, $pattern);
    }
}
