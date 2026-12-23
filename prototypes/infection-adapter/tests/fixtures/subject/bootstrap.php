<?php

declare(strict_types=1);

require getenv('STREAM_PREPROCESS_FIXTURE_AUTOLOAD') ?: __DIR__ . '/../../../vendor/autoload.php';

use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Scalar\Int_;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;

$eraseSource = null;
if (getenv('STREAM_PREPROCESS_FIXTURE_ERASE') === '1') {
    $eraseSource = file_get_contents(__DIR__ . '/src/Calculator.php');
    if ($eraseSource === false) {
        throw new RuntimeException('Cannot read fixture source.');
    }
}
$GLOBALS['fixture_pipeline_reads'] = 0;
$GLOBALS['fixture_ast_operator'] = null;
$pattern = Pattern::suffix(__DIR__ . '/src/Calculator.php');
Pipe::before(static function (StreamRequest $request): StreamRequest {
    ++$GLOBALS['fixture_pipeline_reads'];

    return $request;
}, pattern: $pattern);
AstBridge::registerGlobal($pattern);
Pipe::transform(static function (StreamResponse $response): StreamResponse {
    $document = $response->getAttribute(AstDocument::ATTRIBUTE);
    if (!$document instanceof AstDocument) {
        throw new RuntimeException('Shared AST was not attached.');
    }
    $class = null;
    foreach ($document->nodes() as $node) {
        if ($node instanceof Class_) {
            $class = $node;
            break;
        }
    }
    if (!$class instanceof Class_) {
        throw new RuntimeException('Calculator class was not parsed.');
    }
    $return = $class->stmts[0]->stmts[0];
    $operator = $return->expr;
    $GLOBALS['fixture_ast_operator'] = match (true) {
        $operator instanceof Plus => 'plus',
        $operator instanceof Minus => 'minus',
        default => 'other',
    };
    $return->expr = new Plus($operator, new Int_(0));
    $document->markDirty();

    return $response;
}, Priority::Instrument, $pattern);

// Infection loads the interceptor only for mutant subprocesses, not the initial test run.
if (class_exists(StreamPreprocess\InfectionAdapter\Adapter::class, false)) {
    switch (getenv('INFECTION_ADAPTER_FIXTURE_MODE')) {
        case 'shutdown-reset':
            register_shutdown_function(static fn () => Pipe::reset());
            break;
        case 'shutdown-attach':
            register_shutdown_function(static fn () => Pipe::attach(new StreamPreprocess\Pipeline\Pipeline()));
            break;
        case 'after-reset':
            require __DIR__ . '/src/Calculator.php';
            Pipe::reset();
            break;
        case 'after-attach':
            require __DIR__ . '/src/Calculator.php';
            Pipe::attach(new StreamPreprocess\Pipeline\Pipeline());
            break;
        case 'reset':
            Pipe::reset();
            break;
        case 'attach':
            Pipe::attach(new StreamPreprocess\Pipeline\Pipeline());
            break;
    }
}

// Simulate an outer middleware that discards the processed stream.
if ($eraseSource !== null) {
    Pipe::middleware(static function (StreamRequest $request, \StreamPreprocess\Pipeline\HandlerInterface $handler) use ($eraseSource): StreamResponse {
        $response = $handler->handle($request);
        $response->getStream();
        $stream = fopen('php://temp', 'w+');
        if ($stream === false || fwrite($stream, $eraseSource) !== strlen($eraseSource) || !rewind($stream)) {
            throw new RuntimeException('Unable to restore fixture source.');
        }
        return $response->withResource($stream);
    }, priority: -2000, pattern: $pattern);
}
