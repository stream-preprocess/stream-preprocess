<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

require __DIR__ . '/../../../../../vendor/autoload.php';

use LengthException;
use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamObserver;
use function fclose;
use function fstat;
use function fwrite;
use function rewind;
use function str_repeat;
use function strlen;
use function tmpfile;

$source = tmpfile();
if ($source === false) {
    throw new RuntimeException('Unable to create source.');
}
$block = str_repeat('0123456789abcdef', 4096);
for ($i = 0; $i < 512; ++$i) {
    if (fwrite($source, $block) !== strlen($block)) {
        throw new RuntimeException('Unable to write source.');
    }
}
rewind($source);
$size = 512 * strlen($block);
$counts = [];
foreach ([4096, 65536] as $chunkSize) {
    FinalStreamObserver::register(static function (StreamRequest $request, FinalStreamContent $content) use (&$counts, $chunkSize, $size): void {
        $count = 0;
        $content->forEachChunk(static function (string $chunk) use (&$count, $chunkSize): void {
            if (strlen($chunk) > $chunkSize) {
                throw new RuntimeException('Chunk exceeded requested size.');
            }
            $count += strlen($chunk);
        }, $chunkSize);
        if ($count !== $size) {
            throw new RuntimeException('Incorrect byte count.');
        }
        $counts[] = $count;
        try {
            $content->readAll(1024);
            throw new RuntimeException('readAll limit was not enforced.');
        } catch (LengthException) {
        }
    }, static function (StreamRequest $request): void {});
}
$snapshotOwner = null;
$result = FinalStreamObserver::observe(FinalStreamObserver::snapshot(), new StreamRequest('/large'), $source, $snapshotOwner);
$stat = fstat($result);
if ($stat === false || $stat['size'] !== $size || $counts !== [$size, $size]) {
    throw new RuntimeException('Incorrect snapshot result.');
}
fclose($result);
$snapshotOwner = null;
fclose($source);
echo 'ok';
