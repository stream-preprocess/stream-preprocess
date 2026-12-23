<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
$cases = [
    ['normal', 'subject', $root . '/bootstrap.php', true],
    ['reset', 'subject', $root . '/bootstrap.php', false],
    ['attach', 'subject', $root . '/bootstrap.php', false],
    ['after-reset', 'subject', $root . '/bootstrap.php', false],
    ['after-attach', 'subject', $root . '/bootstrap.php', false],
    ['shutdown-reset', 'subject', $root . '/bootstrap.php', false],
    ['shutdown-attach', 'subject', $root . '/bootstrap.php', false],
    ['missing-receipt', 'subject', __DIR__ . '/fixtures/no-receipt.php', false],
    ['wrong-receipt', 'subject', __DIR__ . '/fixtures/wrong-receipt.php', false],
    ['default', 'default-subject', false, true],
];
foreach ($cases as [$name, $subject, $bootstrap, $success]) {
    $report = sys_get_temp_dir() . '/infection-hook-' . getmypid() . '-' . $name . '.json';
    $process = new Process(
        [PHP_BINARY, $root . '/vendor/bin/infection', '--threads=2', '--no-interaction', '--no-progress', '--min-msi=100', '--logger-json=' . $report],
        __DIR__ . '/fixtures/' . $subject,
        ['INFECTION_MUTANT_ADAPTER_BOOTSTRAP' => $bootstrap, 'INFECTION_ADAPTER_FIXTURE_MODE' => $name],
        timeout: 60,
    );
    $process->run();
    $output = $process->getOutput() . $process->getErrorOutput();
    if ($success) {
        if (!$process->isSuccessful() || !str_contains($output, '2 mutants were killed')) {
            throw new RuntimeException($name . ' did not kill both mutants (exit ' . $process->getExitCode() . "): " . $output);
        }
        $data = json_decode((string) file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
        if (count($data['killed'] ?? []) !== 2) {
            throw new RuntimeException($name . ' did not report both killed mutants.');
        }
        if ($name === 'normal') {
            $text = json_encode($data, JSON_THROW_ON_ERROR);
            if (!str_contains($text, '1 is identical to 3') || !str_contains($text, '3 is identical to 1')) {
                throw new RuntimeException('Mutant-specific assertion failures are missing.');
            }
        }
    } elseif ($process->isSuccessful() || !str_contains($output, 'Mutant application was not verified; mutation results are invalid.') || str_contains($output, 'OPcache preload is configured')) {
        throw new RuntimeException($name . ' was not rejected (exit ' . $process->getExitCode() . "): " . $output);
    }
    @unlink($report);
    echo $name . ': ok (exit ' . $process->getExitCode() . ")\n";
}
