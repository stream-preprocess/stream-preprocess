<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use RuntimeException;
use StreamPreprocess\Pipeline\Internal\FinalStreamContent;
use StreamPreprocess\Pipeline\Internal\FinalStreamInspectorSet;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use function class_exists;
use function constant;
use function dirname;
use function file_put_contents;
use function is_array;
use function is_string;
use function json_encode;
use function str_contains;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments) || !isset($arguments[1]) || !is_string($arguments[1])) {
    throw new RuntimeException('Source path required');
}
$file = $arguments[1];
$inspectors = new FinalStreamInspectorSet();
$inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($file): void {
    if (!str_contains($content->readAll(4096), "'verified'")) {
        throw new RuntimeException('Unexpected snapshot');
    }
    file_put_contents($file, "<?php class OpcacheInspectedSample { const VALUE = 'changed'; }");
}, static function (StreamRequest $request): void {});
$runner = new AutoloaderRunner(new Pipeline(), static fn (string $class): string => $file, dirname($file), $inspectors);
$runner->loadClass('OpcacheInspectedSample');
$class = 'OpcacheInspectedSample';
if (!class_exists($class, false)) {
    throw new RuntimeException('Class was not loaded');
}
echo json_encode([constant($class . '::VALUE'), constant($class . '::FILE'), constant($class . '::DIR')]);
