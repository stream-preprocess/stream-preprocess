<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/vendor/autoload.php';

$adapter = realpath(__DIR__ . '/../infection-adapter');
if ($adapter === false) {
    throw new RuntimeException('Infection adapter prototype is unavailable.');
}
$fixture = $adapter . '/tests/fixtures/subject';
$configFile = tempnam($fixture, '.infection-comparison-');
$tempDir = sys_get_temp_dir() . '/infection-comparison-' . bin2hex(random_bytes(12));
if ($configFile === false) {
    throw new RuntimeException('Unable to create comparison configuration.');
}
$config = json_decode((string) file_get_contents($fixture . '/infection.json.dist'), true, flags: JSON_THROW_ON_ERROR);
$config['tmpDir'] = $tempDir;
file_put_contents($configFile, json_encode($config, JSON_THROW_ON_ERROR));
register_shutdown_function(static function () use ($configFile, $tempDir): void {
    if (is_file($configFile)) {
        unlink($configFile);
    }
    if (is_dir($tempDir)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($tempDir);
    }
});
foreach ([false, true] as $erase) {
    $label = $erase ? 'replaced final stream' : 'composed AST';
    $own = new Process([PHP_BINARY, __DIR__ . '/run.php', ...($erase ? ['--erase'] : [])], __DIR__, timeout: 60);
    $own->run();
    $output = $own->getOutput() . $own->getErrorOutput();
    if ((!$erase && ($own->getExitCode() !== 0 || !str_contains($output, 'KILLED'))) ||
        ($erase && ($own->getExitCode() !== 2 || !str_contains($output, 'Final source does not contain the expected mutation')))) {
        throw new RuntimeException("Independent runner failed ($label):\n" . $output);
    }
    $report = tempnam(sys_get_temp_dir(), 'infection-comparison-');
    if ($report === false) {
        throw new RuntimeException('Unable to create report.');
    }
    try {
        $infection = new Process(
            [PHP_BINARY, $adapter . '/vendor/bin/infection', '--configuration=' . $configFile, '--threads=1', '--no-interaction', '--no-progress', '--mutators=Plus', '--min-msi=0', '--logger-json=' . $report],
            $fixture,
            [
                'INFECTION_MUTANT_ADAPTER_BOOTSTRAP' => $adapter . '/bootstrap.php',
                'INFECTION_ADAPTER_FIXTURE_MODE' => 'normal',
                'STREAM_PREPROCESS_FIXTURE_ERASE' => $erase ? '1' : '0',
                'STREAM_PREPROCESS_FIXTURE_AUTOLOAD' => false,
            ],
            timeout: 60,
        );
        $infection->run();
        if (!$infection->isSuccessful()) {
            throw new RuntimeException("Infection failed ($label):\n" . $infection->getOutput() . $infection->getErrorOutput());
        }
        $data = json_decode((string) file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
        $expected = $erase ? 'escaped' : 'killed';
        if (count($data[$expected] ?? []) !== 1 || count($data[$erase ? 'killed' : 'escaped'] ?? []) !== 0) {
            throw new RuntimeException("Unexpected Infection result ($label).");
        }
        echo $label . ': independent=' . ($erase ? 'INVALID (exit 2)' : 'KILLED (exit 0)') . ', Infection=' . strtoupper($expected) . " (exit 0)\n";
    } finally {
        unlink($report);
    }
}
