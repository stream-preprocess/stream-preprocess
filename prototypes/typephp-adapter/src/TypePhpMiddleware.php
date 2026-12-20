<?php

declare(strict_types=1);

namespace StreamPreprocess\TypePhp;

use LogicException;
use RuntimeException;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\MiddlewareInterface;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use TypePHP\TypePHP;
use function fopen;
use function fwrite;
use function is_file;
use function realpath;
use function rewind;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function stream_get_meta_data;
use function substr;

/**
 * Proof-of-concept middleware using only TypePHP's proposed public pipeline API
 * (zero TypePHP\Internal\* dependencies).
 *
 * Place this middleware OUTSIDE AstBridge's AstMiddleware (priority < 1000)
 * so that shared AST transforms (e.g. power-assert) are already flushed before
 * TypePHP parses, injects contracts, and prints with TypePHPPrinter.
 */
final class TypePhpMiddleware implements MiddlewareInterface
{
    private const AST_ATTRIBUTE = 'stream-preprocess.php-parser-bridge.ast';

    private static bool $internalPathRegistered = false;

    public function __construct(
        private readonly bool $includeOnly = true,
        private readonly bool $resolveRealPath = true,
        private readonly bool $useFileFilter = true,
        string $cacheSalt = '',
    ) {
        if (!self::$internalPathRegistered) {
            TypePHP::registerInternalPath(__DIR__);
            self::$internalPathRegistered = true;
        }

        if ($cacheSalt !== '') {
            TypePHP::setCacheSalt($cacheSalt);
        }
    }

    public function process(StreamRequest $request, HandlerInterface $handler): StreamResponse
    {
        if (TypePHP::isStreamWrapperRegistered()) {
            throw new LogicException(
                'TypePHP\'s native file:// StreamWrapper is already registered. '
                . 'Disable auto-boot (extra.typephp.auto-boot: false or auto_boot => false in typephp.php) '
                . 'when using TypePhpMiddleware.'
            );
        }

        if ($this->includeOnly && ($request->options & TypePHP::STREAM_OPEN_FOR_INCLUDE) === 0) {
            return $handler->handle($request);
        }

        $isTypePhpEnabled = TypePHP::isEnabled();
        $resolvedPath = $this->resolvePath($request->path);
        $hasPreprocessor = TypePHP::hasPreprocessorExtension($resolvedPath);

        if (!$isTypePhpEnabled && !$hasPreprocessor) {
            return $handler->handle($request);
        }

        $isAppFile = !$this->useFileFilter || TypePHP::shouldTransformPath($resolvedPath);
        if (!$isAppFile && !$hasPreprocessor) {
            return $handler->handle($request);
        }

        // Run downstream handlers first (including AstMiddleware flushing shared AST transforms).
        $response = $handler->handle($request);

        $stream = $response->getStream();
        $meta = stream_get_meta_data($stream);
        if ($meta['seekable']) {
            rewind($stream);
        }

        $source = stream_get_contents($stream);
        if ($source === false) {
            throw new RuntimeException("Failed to read stream for '{$resolvedPath}'.");
        }

        $instrumentPhase2 = $isAppFile && $isTypePhpEnabled;
        $transformed = $instrumentPhase2
            ? TypePHP::transformSource($source, $resolvedPath)
            : TypePHP::preprocessSource($source, $resolvedPath);

        if ($instrumentPhase2 && TypePHP::shouldTrackTelemetry()) {
            TypePHP::recordInstrumentedFile($resolvedPath);
        }

        if ($transformed === $source) {
            if ($meta['seekable']) {
                rewind($stream);
            }

            return $response;
        }

        $temp = fopen('php://temp', 'r+');
        if ($temp === false) {
            throw new RuntimeException('Failed to open php://temp stream.');
        }

        fwrite($temp, $transformed);
        rewind($temp);

        $updated = $response->withResource($temp);
        if ($updated->getAttribute(self::AST_ATTRIBUTE) !== null) {
            $updated = $updated->withAttribute(self::AST_ATTRIBUTE, null);
        }

        return $updated;
    }

    private function resolvePath(string $path): string
    {
        $clean = str_starts_with($path, 'file://') ? substr($path, 7) : $path;

        if ($this->resolveRealPath && is_file($clean)) {
            $real = realpath($clean);
            if ($real !== false) {
                return str_replace('\\', '/', $real);
            }
        }

        return str_replace('\\', '/', $clean);
    }
}
