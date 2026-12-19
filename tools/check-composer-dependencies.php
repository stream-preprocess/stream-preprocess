<?php

declare(strict_types=1);

namespace StreamPreprocess\Tools;

use JsonException;
use RuntimeException;
use function array_key_exists;
use function dirname;
use function file_get_contents;
use function fwrite;
use function glob;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;
use const JSON_THROW_ON_ERROR;
use const STDERR;
use const STDOUT;

require __DIR__ . '/DependencyConstraints.php';

/**
 * @return array{name: string, require: array<string, string>}
 */
function readComposerManifest(string $path): array
{
    $json = file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException(sprintf('Cannot read %s.', $path));
    }
    $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['name']) || !is_string($data['name']) || $data['name'] === '') {
        throw new RuntimeException(sprintf('%s must have a package name.', $path));
    }
    $requires = $data['require'] ?? [];
    if (!is_array($requires)) {
        throw new RuntimeException(sprintf('%s has an invalid require section.', $path));
    }
    foreach ($requires as $name => $constraint) {
        if (!is_string($name) || !is_string($constraint)) {
            throw new RuntimeException(sprintf('%s has an invalid requirement.', $path));
        }
    }

    return [
        'name' => $data['name'],
        'require' => $requires,
    ];
}

try {
    $root = $argv[1] ?? dirname(__DIR__);
    $rootManifest = readComposerManifest($root . '/composer.json');
    $paths = glob($root . '/packages/*/*/composer.json');
    if ($paths === false || $paths === []) {
        throw new RuntimeException('No package composer.json files found.');
    }
    $packages = [];
    $names = [];
    foreach ($paths as $path) {
        $package = readComposerManifest($path);
        if (array_key_exists($package['name'], $names)) {
            throw new RuntimeException(sprintf('Duplicate package name: %s.', $package['name']));
        }
        $names[$package['name']] = true;
        $packages[] = $package;
    }
    $errors = DependencyConstraints::check($rootManifest['require'], $packages);
    foreach ($errors as $error) {
        fwrite(STDERR, $error . "\n");
    }
    if ($errors !== []) {
        exit(1);
    }
    fwrite(STDOUT, "Composer dependency constraints match.\n");
} catch (JsonException|RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
