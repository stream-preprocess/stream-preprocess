<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function class_exists;
use function file_put_contents;
use function fopen;
use function ini_get;
use function is_file;
use function realpath;
use function strlen;

/** @internal */
final class Adapter
{
    private const STREAM_OPEN_FOR_INCLUDE = 0x80;

    private const PRELOAD_UNVERIFIED = 'unverified:opcache-preload';

    /**
     * @param (Closure(FinalStreamContent): bool)|null $verifyFinalStream
     */
    public static function install(string $file, string $mutant, string $receipt, ?Closure $verifyFinalStream = null): void
    {
        $preload = ini_get('opcache.preload');
        if ($preload !== false && $preload !== '') {
            if (@file_put_contents($receipt, self::PRELOAD_UNVERIFIED) !== strlen(self::PRELOAD_UNVERIFIED)) {
                throw new RuntimeException('Unable to report that OPcache preload prevents mutant verification.');
            }
            throw new RuntimeException('Mutant application cannot be verified when OPcache preload is configured.');
        }

        $original = realpath($file);
        $replacement = realpath($mutant);
        if ($original === false || !is_file($original)) {
            throw new InvalidArgumentException('File to intercept does not exist: ' . $file);
        }
        if ($replacement === false || !is_file($replacement)) {
            throw new InvalidArgumentException('Mutant file does not exist: ' . $mutant);
        }
        class_exists(MutantPattern::class);
        class_exists(MutationScope::class);
        class_exists(ApplicationGuard::class);
        class_exists(StreamRequest::class);
        class_exists(StreamResponse::class);
        $guard = new ApplicationGuard($receipt, $verifyFinalStream !== null);
        $guard->register();
        $scope = new MutationScope();
        $pattern = new MutantPattern($original);
        if ($verifyFinalStream !== null) {
            FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($verifyFinalStream, $guard, $pattern): void {
                if (($request->options & self::STREAM_OPEN_FOR_INCLUDE) === 0 || !$pattern->matches($request->path)) {
                    return;
                }
                try {
                    $guard->recordFinalResult($verifyFinalStream($content));
                } catch (Throwable $exception) {
                    $guard->recordFinalResult(false);
                    throw $exception;
                }
            }, static function (StreamRequest $request) use ($guard, $pattern): void {
                if (($request->options & self::STREAM_OPEN_FOR_INCLUDE) !== 0 && $pattern->matches($request->path)) {
                    $guard->recordFinalResult(false);
                }
            });
        }
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $handler) use ($scope): StreamResponse {
            if (($request->options & self::STREAM_OPEN_FOR_INCLUDE) === 0) {
                return $handler->handle($request);
            }
            $scope->enter();
            try {
                return $handler->handle($request);
            } finally {
                $scope->leave();
            }
        }, priority: -1000, pattern: $pattern);
        Pipe::transform(static function (StreamResponse $response) use ($scope, $replacement, $guard): StreamResponse {
            if (!$scope->active()) {
                return $response;
            }

            return $response->withLazy(static function () use ($replacement, $guard) {
                $stream = fopen($replacement, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to open mutant file: ' . $replacement);
                }
                $guard->markApplied();

                return $stream;
            });
        }, priority: -1000, pattern: $pattern);
    }
}
