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
use function is_string;
use function json_encode;
use function opcache_compile_file;
use function opcache_get_status;
use function opcache_is_script_cached;
use function str_contains;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$file = $_GET['file'] ?? null;
$action = $_GET['action'] ?? null;
if (!is_string($file) || !is_string($action)) {
    throw new RuntimeException('Invalid request');
}
if ($action === 'warm') {
    $status = opcache_get_status();
    echo json_encode([
        'enabled' => $status !== false && $status['opcache_enabled'] === true,
        'compiled' => opcache_compile_file($file),
        'cached' => opcache_is_script_cached($file),
    ]);

    return;
}
$class = $_GET['class'] ?? null;
if (!is_string($class)) {
    throw new RuntimeException('Class required');
}
$cachedBefore = opcache_is_script_cached($file);
$declaredBefore = class_exists($class, false);
$state = new class() {
    public int $calls = 0;
};
$inspectors = new FinalStreamInspectorSet();
$inspectors->register(static function (StreamRequest $request, FinalStreamContent $content) use ($file, $class, $state): void {
    ++$state->calls;
    if (!str_contains($content->readAll(4096), "'verified'")) {
        throw new RuntimeException('Unexpected snapshot');
    }
    file_put_contents($file, '<?php class ' . $class . " { const VALUE = 'changed'; }");
}, static function (StreamRequest $request): void {});
$runner = new AutoloaderRunner(new Pipeline(), static fn (string $name): string => $file, dirname($file), $inspectors);
$loaded = $runner->loadClass($class);
echo json_encode([
    'cached_before' => $cachedBefore,
    'declared_before' => $declaredBefore,
    'loaded' => $loaded,
    'inspections' => $state->calls,
    'value' => class_exists($class, false) ? constant($class . '::VALUE') : null,
    'file' => class_exists($class, false) ? constant($class . '::FILE') : null,
    'dir' => class_exists($class, false) ? constant($class . '::DIR') : null,
]);
