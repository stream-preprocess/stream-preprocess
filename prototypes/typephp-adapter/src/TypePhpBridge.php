<?php

declare(strict_types=1);

namespace StreamPreprocess\TypePhp;

use StreamPreprocess\Pipeline\PathPatternInterface;
use StreamPreprocess\Pipeline\Pattern\Ext;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\Config;

/**
 * Convenience registration helper mirroring AstBridge.
 *
 * Default priority is Priority::Normal (0), which sits outside AstBridge's
 * AstMiddleware (1000) so shared AST transforms are rendered before TypePHP runs.
 */
final readonly class TypePhpBridge
{
    public const int DEFAULT_PRIORITY = Priority::Normal->value;

    public static function register(
        Pipeline $pipeline,
        ?PathPatternInterface $pattern = new Ext('php'),
        int|Priority $priority = self::DEFAULT_PRIORITY,
        bool $includeOnly = false,
        bool $resolveRealPath = true,
        bool $useFileFilter = true,
    ): Pipeline {
        self::bootstrapReportModeIfNeeded();

        $pipeline->middleware(
            new TypePhpMiddleware(
                includeOnly: $includeOnly,
                resolveRealPath: $resolveRealPath,
                useFileFilter: $useFileFilter,
            ),
            $priority,
            $pattern,
        );

        return $pipeline;
    }

    public static function registerGlobal(
        ?PathPatternInterface $pattern = new Ext('php'),
        int|Priority $priority = self::DEFAULT_PRIORITY,
        bool $includeOnly = true,
        bool $resolveRealPath = true,
        bool $useFileFilter = true,
    ): void {
        self::bootstrapReportModeIfNeeded();

        Pipe::middleware(
            new TypePhpMiddleware(
                includeOnly: $includeOnly,
                resolveRealPath: $resolveRealPath,
                useFileFilter: $useFileFilter,
            ),
            $priority,
            $pattern,
        );
    }

    private static function bootstrapReportModeIfNeeded(): void
    {
        if (Config::isEnabled() && Config::getOnViolation() === 'report') {
            ViolationCollector::registerShutdownHandler();
        }
    }
}
