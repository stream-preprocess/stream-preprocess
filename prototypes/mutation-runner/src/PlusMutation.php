<?php

declare(strict_types=1);

namespace StreamPreprocess\MutationPrototype;

use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use RuntimeException;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;

/** A deliberately fixture-specific experiment, not a general mutation engine. */
final class PlusMutation
{
    public static function register(string $path, string $receipt): void
    {
        $pattern = Pattern::suffix($path);
        // This outer observer runs after the fixture's middleware has returned.
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $handler) use ($receipt): StreamResponse {
            $response = $handler->handle($request);
            $stream = $response->getStream();
            $position = ftell($stream);
            if ($position === false) {
                throw new RuntimeException('Final stream position is unavailable.');
            }
            $source = stream_get_contents($stream);
            if ($source === false || fseek($stream, $position) !== 0) {
                throw new RuntimeException('Cannot inspect and restore final stream.');
            }
            $nodes = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
            $return = self::findReturn($nodes);
            // Fixture instrumentation wraps the original expression as (expression + 0).
            if (!$return->expr instanceof Plus || !$return->expr->left instanceof Minus) {
                throw new RuntimeException('Final source does not contain the expected mutation.');
            }
            if (file_put_contents($receipt, 'verified') !== 8) {
                throw new RuntimeException('Cannot write mutation receipt.');
            }
            return $response;
        }, PHP_INT_MIN, $pattern);

        Pipe::transform(static function (StreamResponse $response): StreamResponse {
            $document = $response->getAttribute(AstDocument::ATTRIBUTE);
            if (!$document instanceof AstDocument) {
                throw new RuntimeException('Shared AST is unavailable.');
            }
            $return = self::findReturn($document->nodes());
            if (!$return->expr instanceof Plus || !$return->expr->left instanceof Plus) {
                throw new RuntimeException('Expected fixture addition was not found.');
            }
            $plus = $return->expr->left;
            $attributes = $plus->getAttributes();
            unset($attributes['origNode']);
            $return->expr->left = new Minus($plus->left, $plus->right, $attributes);
            $document->markDirty();
            return $response;
        }, PHP_INT_MAX, $pattern);
    }

    /** @param array<\PhpParser\Node\Stmt> $nodes */
    private static function findReturn(array $nodes): Return_
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Class_ || $node->name?->toString() !== 'Calculator') {
                continue;
            }
            $method = $node->getMethod('addOne');
            $return = $method?->stmts[0] ?? null;
            if ($return instanceof Return_) {
                return $return;
            }
        }
        throw new RuntimeException('Calculator::addOne return was not found.');
    }
}
