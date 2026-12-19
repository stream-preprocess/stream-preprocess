<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal;

require __DIR__ . '/../../../../vendor/autoload.php';

use StreamPreprocess\Pipeline\StreamResponse;
use function fopen;
use function fwrite;
use function rewind;
use function str_contains;
use function stream_get_contents;

$source = <<<'CODE'
<?php
// final class untouched
final class Sample { final public function value() { return 'final'; } }
CODE;
$stream = fopen('php://temp', 'w+');
if ($stream === false) {
    throw new \RuntimeException('Unable to create stream.');
}
fwrite($stream, $source);
rewind($stream);
$output = stream_get_contents((new UnfinalTransformer())->transform(StreamResponse::fromResource($stream))->getStream());
if (str_contains($output, 'final class Sample') || str_contains($output, 'final public') || !str_contains($output, "return 'final'") || !str_contains($output, '// final class untouched')) {
    throw new \RuntimeException('Token transformation failed');
}
echo "unfinal token smoke test passed\n";
