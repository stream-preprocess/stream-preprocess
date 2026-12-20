<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

require __DIR__ . '/../../../../vendor/autoload.php';

use RuntimeException;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;
use function fclose;
use function fopen;
use function fwrite;
use function rewind;
use function str_contains;
use function stream_get_contents;

$source = '<?php final class Demo { public function t(): void { $this->assert($foo === $bar->buz, \'message\'); } }';
$stream = fopen('php://temp', 'w+');
if ($stream === false) {
    throw new RuntimeException('Unable to open memory stream.');
}
fwrite($stream, $source);
rewind($stream);

$pipeline = AstBridge::register(new Pipeline());
$pipeline->transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));

$loader = new class($stream) implements HandlerInterface {
    /**
     * @param resource $stream
     */
    public function __construct(
        private mixed $stream,
    ) {
    }

    public function handle(StreamRequest $request): StreamResponse
    {
        return StreamResponse::fromResource($this->stream);
    }
};

$out = $pipeline->process(new StreamRequest('/app/DemoTest.php'), $loader)->getStream();
$transformed = stream_get_contents($out);
if ($out !== $stream) {
    fclose($out);
}
fclose($stream);

if ($transformed === false || !str_contains($transformed, '${"\x00result"}[0] = $bar->buz')) {
    throw new RuntimeException('PowerAssert smoke transformation failed: ' . (string)$transformed);
}

echo "power-assert smoke test passed\n";
