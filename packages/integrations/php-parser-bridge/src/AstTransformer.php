<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

use RuntimeException;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\Pipeline\TransformerInterface;
use function fseek;
use function ftell;
use function stream_get_contents;
use function stream_get_meta_data;

final readonly class AstTransformer implements TransformerInterface
{
    public function transform(StreamResponse $response): StreamResponse
    {
        if ($response->getAttribute(AstDocument::ATTRIBUTE) instanceof AstDocument) {
            return $response;
        }

        return $response->withAttribute(AstDocument::ATTRIBUTE, new AstDocument(static function () use ($response): string {
            $stream = $response->getStream();
            $position = ftell($stream);
            if ($position === false || !stream_get_meta_data($stream)['seekable']) {
                throw new RuntimeException('AST parsing requires a seekable stream.');
            }
            try {
                $source = stream_get_contents($stream);
            } finally {
                if (fseek($stream, $position) !== 0) {
                    throw new RuntimeException('Unable to restore the stream position.');
                }
            }
            if ($source === false) {
                throw new RuntimeException('Unable to read source.');
            }

            return $source;
        }));
    }
}
