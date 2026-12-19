<?php

declare(strict_types=1);

namespace StreamPreprocess\PhpParserBridge;

require __DIR__ . '/../../../../vendor/autoload.php';

use PhpParser\Node\Stmt\Class_;
use RuntimeException;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function rewind;
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

$source = '<?php final class Example {}';
$stream = fopen('php://temp', 'w+');
if ($stream === false) {
    throw new RuntimeException('Unable to create stream.');
}
fwrite($stream, $source);
rewind($stream);
$response = (new AstTransformer())->transform(StreamResponse::fromResource($stream));
$handler = new class($response) implements HandlerInterface {
    public function __construct(
        private StreamResponse $response,
    ) {
    }

    public function handle(StreamRequest $request): StreamResponse
    {
        $document = $this->response->getAttribute(AstDocument::ATTRIBUTE);
        if (!$document instanceof AstDocument || !$document->nodes()[0] instanceof Class_) {
            throw new RuntimeException('AST document not attached');
        }
        $document->nodes()[0]->flags &= ~Class_::MODIFIER_FINAL;
        $document->markDirty();

        return $this->response;
    }
};
$result = (new AstMiddleware())->process(new StreamRequest('example.php'), $handler);
$output = stream_get_contents($result->getStream());
if ($output === false || str_contains($output, 'final class')) {
    throw new RuntimeException('Shared AST transformation failed');
}
echo "shared AST smoke test passed\n";

$path = tempnam(sys_get_temp_dir(), 'preprocess-');
if ($path === false) {
    throw new RuntimeException('Unable to create file.');
}
file_put_contents($path, $source);
try {
    $pattern = Pattern::suffix($path);
    Pipe::middleware(new AstMiddleware(), pattern: $pattern);
    Pipe::transform(new AstTransformer(), priority: Priority::Macro, pattern: $pattern);
    Pipe::transform(static function (StreamResponse $response): StreamResponse {
        $document = $response->getAttribute(AstDocument::ATTRIBUTE);
        if (!$document instanceof AstDocument || !$document->nodes()[0] instanceof Class_) {
            throw new RuntimeException('AST document not attached');
        }
        $document->nodes()[0]->flags &= ~Class_::MODIFIER_FINAL;
        $document->markDirty();

        return $response;
    }, Priority::Final, $pattern);
    $output = file_get_contents($path);
    if ($output === false || str_contains($output, 'final class')) {
        throw new RuntimeException('Pipeline integration failed');
    }
} finally {
    Pipe::reset();
    unlink($path);
}
echo "pipeline integration smoke test passed\n";
