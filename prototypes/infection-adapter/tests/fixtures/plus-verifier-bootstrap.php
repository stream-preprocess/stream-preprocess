<?php

declare(strict_types=1);

use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use StreamPreprocess\InfectionAdapter\Adapter;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;

require_once __DIR__ . '/../../vendor/autoload.php';

return static function (string $original, string $mutant, string $receipt): void {
    // This verifier deliberately supports only the fixture's Plus mutation.
    $parser = (new ParserFactory())->createForHostVersion();
    $find = static function (array $nodes): ?Return_ {
        foreach ($nodes as $node) {
            if ($node instanceof Class_ && $node->name?->toString() === 'Calculator') {
                $return = $node->getMethod('addOne')?->stmts[0] ?? null;
                return $return instanceof Return_ ? $return : null;
            }
        }
        return null;
    };
    $isExpectedMinus = static fn ($node): bool => $node instanceof Minus
        && $node->left instanceof Variable && $node->left->name === 'value'
        && $node->right instanceof Int_ && $node->right->value === 1;
    $mutantSource = file_get_contents($mutant);
    if ($mutantSource === false) {
        throw new RuntimeException('Cannot read mutant source.');
    }
    $mutatedReturn = $find($parser->parse($mutantSource) ?? []);
    if ($mutatedReturn === null || !$isExpectedMinus($mutatedReturn->expr)) {
        throw new RuntimeException('Unsupported fixture mutant.');
    }
    if (getenv('STREAM_PREPROCESS_FIXTURE_OUTERMOST_ERASE') === '1') {
        $originalSource = file_get_contents($original);
        if ($originalSource === false) {
            throw new RuntimeException('Cannot read original source.');
        }
        // Registered before the adapter at the minimum priority, so this is outermost.
        Pipe::middleware(static function (StreamRequest $request, HandlerInterface $handler) use ($originalSource): StreamResponse {
            $response = $handler->handle($request);
            $response->getStream();
            $stream = fopen('php://temp', 'w+');
            if ($stream === false || fwrite($stream, $originalSource) !== strlen($originalSource) || !rewind($stream)) {
                throw new RuntimeException('Cannot replace final stream.');
            }
            return $response->withResource($stream);
        }, PHP_INT_MIN, Pattern::suffix((string) realpath($original)));
    }
    if (getenv('STREAM_PREPROCESS_EXTRA_INSPECTOR') === '1') {
        FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use ($original): void {
            if (($request->options & 0x80) !== 0 && realpath($request->path) === realpath($original)) {
                $content->forEachChunk(static function (string $chunk): void {
                    if ($chunk !== '') {
                        $chunk[0] = 'X';
                    }
                }, 7);
            }
        }, static function (StreamRequest $request): void {});
    }
    $limit = (int) (getenv('STREAM_PREPROCESS_FINAL_LIMIT') ?: 1048576);
    Adapter::install($original, $mutant, $receipt, static function (FinalStreamContent $content) use ($parser, $find, $isExpectedMinus, $limit): bool {
        $return = $find($parser->parse($content->readAll($limit)) ?? []);
        return $return !== null && $return->expr instanceof Plus
            && $isExpectedMinus($return->expr->left)
            && $return->expr->right instanceof Int_ && $return->expr->right->value === 0;
    });
};
