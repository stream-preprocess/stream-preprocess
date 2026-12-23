<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$fixture = __DIR__ . '/fixtures/subject';
$bootstrap = __DIR__ . '/fixtures/plus-verifier-bootstrap.php';
$cases = [
    ['normal', '0', 'normal', 'Plus', true],
    ['multiple-inspectors', '0', 'normal', 'Plus', true],
    ['limit-exceeded', '0', 'normal', 'Plus', false],
    ['outermost-erasure', '0', 'normal', 'Plus', false],
    ['erased', '1', 'normal', 'Plus', false],
    ['reset', '0', 'reset', 'Plus', false],
    ['attach', '0', 'attach', 'Plus', false],
    ['after-reset', '0', 'after-reset', 'Plus', false],
    ['after-attach', '0', 'after-attach', 'Plus', false],
    ['shutdown-reset', '0', 'shutdown-reset', 'Plus', false],
    ['shutdown-attach', '0', 'shutdown-attach', 'Plus', false],
    ['unsupported-mutator', '0', 'normal', 'Minus', false],
];
foreach ($cases as [$name, $erase, $mode, $mutator, $success]) {
    $report = tempnam(sys_get_temp_dir(), 'infection-final-report-');
    if ($report === false) {
        throw new RuntimeException('Unable to create temporary report.');
    }
    try {
        $process = new Process(
            [PHP_BINARY, $root . '/vendor/bin/infection', '--threads=2', '--no-interaction', '--no-progress', '--mutators=' . $mutator, '--min-msi=0', '--logger-json=' . $report],
            $fixture,
            [
                'INFECTION_MUTANT_ADAPTER_BOOTSTRAP' => $bootstrap,
                'INFECTION_ADAPTER_FIXTURE_MODE' => $mode,
                'STREAM_PREPROCESS_FIXTURE_ERASE' => $erase,
                'STREAM_PREPROCESS_FIXTURE_OUTERMOST_ERASE' => $name === 'outermost-erasure' ? '1' : '0',
                'STREAM_PREPROCESS_EXTRA_INSPECTOR' => $name === 'multiple-inspectors' ? '1' : '0',
                'STREAM_PREPROCESS_FINAL_LIMIT' => $name === 'limit-exceeded' ? '1' : '1048576',
                'STREAM_PREPROCESS_FIXTURE_AUTOLOAD' => false,
            ],
            timeout: 60,
        );
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        if ($success) {
            if ($process->getExitCode() !== 0) {
                throw new RuntimeException("$name failed: " . $output);
            }
            $data = json_decode((string) file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
            if (count($data['killed'] ?? []) !== 1 || count($data['escaped'] ?? []) !== 0 || !str_contains(json_encode($data, JSON_THROW_ON_ERROR), '1 is identical to 3')) {
                throw new RuntimeException('The expected Plus mutant was not killed.');
            }
        } else {
            if ($process->getExitCode() !== 1 || !str_contains($output, 'Mutant application was not verified; mutation results are invalid.')) {
                throw new RuntimeException("$name was not rejected by the parent: " . $output);
            }
            if (file_get_contents($report) !== '' || str_contains($output, 'Generated Reports:')) {
                throw new RuntimeException("$name produced an accepted mutation report.");
            }
        }
        echo $name . ': ok (exit ' . $process->getExitCode() . ")\n";
    } finally {
        unlink($report);
    }
}
