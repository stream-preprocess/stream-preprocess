<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use RuntimeException;
use StreamPreprocess\PhpParserBridge\Internal\StreamWriter;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\MiddlewareInterface;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function fclose;
use function fopen;
use function rewind;

final readonly class AstMiddleware implements MiddlewareInterface
{
    public function process(StreamRequest $request, HandlerInterface $handler): StreamResponse
    {
        $response = $handler->handle($request);
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        if (!$document instanceof AstDocument || !$document->isDirty()) {
            return $response;
        }
        $source = $document->render();
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Unable to create transformed source stream.');
        }
        try {
            StreamWriter::writeAll($stream, $source);
            if (!rewind($stream)) {
                throw new RuntimeException('Unable to rewind transformed source stream.');
            }
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }

        $document->markClean();

        return $response->withResource($stream);
    }
}
