<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/../vendor/autoload.php';

if (!function_exists('opcache_get_status')) {
    echo "preload: skipped (OPcache is unavailable)\n";
    exit(0);
}
$root = dirname(__DIR__);
$fixture = __DIR__ . '/fixtures/subject';
$directory = tempnam(sys_get_temp_dir(), 'infection-preload-');
if ($directory === false || !unlink($directory) || !mkdir($directory)) {
    throw new RuntimeException('Unable to create temporary fixture directory.');
}
$remove = static function (string $path) use (&$remove): void {
    if (!is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $remove($path . '/' . $entry);
        }
    }
    rmdir($path);
};
try {
    mkdir($directory . '/src');
    mkdir($directory . '/tests');
    foreach (['bootstrap.php', 'phpunit.xml.dist', 'src/Calculator.php', 'tests/CalculatorTest.php'] as $file) {
        if (!copy($fixture . '/' . $file, $directory . '/' . $file)) {
            throw new RuntimeException('Unable to copy fixture: ' . $file);
        }
    }
    $wrapper = $directory . '/phpunit-wrapper.php';
    file_put_contents($wrapper, <<<'PHP_CODE'
<?php
$args = array_slice($argv, 1);
$command = [PHP_BINARY];
if (getenv('INFECTION_MUTANT_RECEIPT')) {
    $command[] = '-d';
    $command[] = 'opcache.enable_cli=1';
    $command[] = '-d';
    $command[] = 'opcache.preload=' . getenv('PRELOAD_SMOKE_TARGET');
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $command[] = '-d';
        $command[] = 'opcache.preload_user=root';
    }
}
$command[] = getenv('PRELOAD_SMOKE_PHPUNIT');
$process = proc_open(array_merge($command, $args), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start PHPUnit.');
}
exit(proc_close($process));
PHP_CODE);
    $bootstrap = $directory . '/adapter-bootstrap.php';
    file_put_contents($bootstrap, <<<'PHP_CODE'
<?php
$install = require getenv('PRELOAD_SMOKE_BOOTSTRAP');
return static function (string $original, string $mutant, string $receipt) use ($install): void {
    file_put_contents(getenv('PRELOAD_SMOKE_MARKER'), class_exists('Calculator', false) ? 'preloaded' : 'not-preloaded');
    $install($original, $mutant, $receipt);
};
PHP_CODE);
    $config = json_decode((string) file_get_contents($fixture . '/infection.json.dist'), true, flags: JSON_THROW_ON_ERROR);
    $config['phpUnit']['customPath'] = $wrapper;
    file_put_contents($directory . '/infection.json.dist', json_encode($config, JSON_THROW_ON_ERROR));
    $marker = $directory . '/marker';
    $report = $directory . '/report.json';
    $process = new Process(
        [PHP_BINARY, $root . '/vendor/bin/infection', '--threads=1', '--no-interaction', '--no-progress', '--mutators=Plus', '--min-msi=0', '--logger-json=' . $report],
        $directory,
        [
            'INFECTION_MUTANT_ADAPTER_BOOTSTRAP' => $bootstrap,
            'INFECTION_ADAPTER_FIXTURE_MODE' => 'normal',
            'STREAM_PREPROCESS_FIXTURE_AUTOLOAD' => $root . '/vendor/autoload.php',
            'STREAM_PREPROCESS_FIXTURE_ERASE' => '0',
            'STREAM_PREPROCESS_FIXTURE_OUTERMOST_ERASE' => '0',
            'PRELOAD_SMOKE_TARGET' => $directory . '/src/Calculator.php',
            'PRELOAD_SMOKE_PHPUNIT' => $root . '/vendor/bin/phpunit',
            'PRELOAD_SMOKE_BOOTSTRAP' => __DIR__ . '/fixtures/plus-verifier-bootstrap.php',
            'PRELOAD_SMOKE_MARKER' => $marker,
        ],
        timeout: 60,
    );
    $process->run();
    $output = $process->getOutput() . $process->getErrorOutput();
    if (!is_file($marker) || file_get_contents($marker) !== 'preloaded') {
        throw new RuntimeException('The mutant bootstrap did not observe the preloaded class: ' . $output);
    }
    $compactOutput = preg_replace('/\s+/', '', $output);
    if ($process->getExitCode() !== 1 || $compactOutput === null || !str_contains($compactOutput, 'Mutantapplicationwasnotverified:OPcachepreloadisconfigured;mutationresultsareinvalid.')) {
        throw new RuntimeException('The parent did not reject the preloaded mutant: ' . $output);
    }
    if (is_file($report) && file_get_contents($report) !== '') {
        throw new RuntimeException('The parent accepted a mutation report for the preloaded mutant.');
    }
    echo "preload: rejected by Infection parent (exit 1)\n";
} finally {
    $remove($directory);
}
