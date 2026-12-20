<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\Pipeline\TransformerInterface;
use StreamPreprocess\PowerAssert\Internal\PowerAssertVisitor;

/**
 * Expands `$this->assert($expr[, $message])` calls via the shared {@see AstDocument}.
 *
 * Requires `stream-preprocess/php-parser-bridge` (`AstBridge::register()` or
 * `AstBridge::registerGlobal()`) to attach the shared AST before this transformer runs.
 */
final readonly class PowerAssertTransformer implements TransformerInterface
{
    public function transform(StreamResponse $response): StreamResponse
    {
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        if (!$document instanceof AstDocument) {
            return $response;
        }
        $document->traverse(new PowerAssertVisitor());

        return $response;
    }
}
