<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/vendor/autoload.php';

$fixture = realpath(__DIR__ . '/../infection-adapter/tests/fixtures/subject');
if ($fixture === false) {
    throw new RuntimeException('Fixture is unavailable.');
}
$erase = in_array('--erase', $argv, true);
$run = static function (bool $mutant) use ($fixture, $erase): array {
    $receipt = tempnam(sys_get_temp_dir(), 'mutation-receipt-');
    $junit = tempnam(sys_get_temp_dir(), 'mutation-junit-');
    if ($receipt === false || $junit === false) {
        throw new RuntimeException('Unable to create temporary files.');
    }
    try {
        $process = new Process(
            [PHP_BINARY, __DIR__ . '/vendor/bin/phpunit', '--configuration', $fixture . '/phpunit.xml.dist', '--bootstrap', __DIR__ . '/child-bootstrap.php', '--log-junit', $junit, '--no-coverage'],
            $fixture,
            [
                'STREAM_PREPROCESS_FIXTURE_AUTOLOAD' => __DIR__ . '/vendor/autoload.php',
                'STREAM_PREPROCESS_FIXTURE_ERASE' => $erase ? '1' : '0',
                'MUTATION_PROTOTYPE_ACTIVE' => $mutant ? '1' : '0',
                'MUTATION_PROTOTYPE_RECEIPT' => $receipt,
                'INFECTION_ADAPTER_FIXTURE_MODE' => false,
            ],
            timeout: 30,
        );
        $process->run();
        $xml = @simplexml_load_file($junit);
        $cases = $xml === false ? [] : $xml->xpath('//testcase');
        $failures = $xml === false ? [] : $xml->xpath('//testcase/failure');
        $errors = $xml === false ? [] : $xml->xpath('//testcase/error');
        return [
            'exit' => $process->getExitCode(),
            'tests' => count($cases ?: []),
            'failures' => count($failures ?: []),
            'errors' => count($errors ?: []),
            'failureText' => $failures ? (string) $failures[0] : '',
            'receipt' => file_get_contents($receipt) === 'verified',
            'output' => $process->getOutput() . $process->getErrorOutput(),
        ];
    } finally {
        unlink($receipt);
        unlink($junit);
    }
};
try {
    $baseline = $run(false);
    if ($baseline['exit'] !== 0 || $baseline['tests'] === 0 || $baseline['failures'] !== 0 || $baseline['errors'] !== 0) {
        throw new RuntimeException("Baseline failed:\n" . $baseline['output']);
    }
    $mutant = $run(true);
    if (!$mutant['receipt']) {
        fwrite(STDERR, "INVALID: final mutation was not verified\n" . $mutant['output']);
        exit(2);
    }
    if ($mutant['tests'] === 0 || $mutant['errors'] !== 0) {
        throw new RuntimeException("Mutant test run failed:\n" . $mutant['output']);
    }
    if ($mutant['exit'] === 0 && $mutant['failures'] === 0) {
        echo "SURVIVED\n";
        exit(0);
    }
    if ($mutant['exit'] === 1 && $mutant['failures'] === 1 && str_contains($mutant['failureText'], 'Failed asserting that 1 is identical to 3')) {
        echo "KILLED\n";
        exit(0);
    }
    throw new RuntimeException("Unexpected PHPUnit result:\n" . $mutant['output']);
} catch (Throwable $error) {
    fwrite(STDERR, "ERROR: " . $error->getMessage() . "\n");
    exit(2);
}
