<?php

declare(strict_types=1);

namespace StreamPreprocess\Tools;

use function array_fill_keys;
use function array_key_exists;
use function array_map;
use function sprintf;

final class DependencyConstraints
{
    /**
     * @param array<string, string> $rootRequirements
     * @param list<array{name: string, require: array<string, string>}> $packages
     * @return list<string>
     */
    public static function check(array $rootRequirements, array $packages): array
    {
        $internal = array_fill_keys(array_map(static fn (array $package): string => $package['name'], $packages), true);
        $errors = [];
        foreach ($packages as $package) {
            foreach ($package['require'] as $name => $constraint) {
                if (isset($internal[$name])) {
                    continue;
                }
                if (!array_key_exists($name, $rootRequirements)) {
                    $errors[] = sprintf('%s requires %s (%s), but it is missing from the root require.', $package['name'], $name, $constraint);
                } elseif ($rootRequirements[$name] !== $constraint) {
                    $errors[] = sprintf('%s requires %s (%s), but the root requires %s.', $package['name'], $name, $constraint, $rootRequirements[$name]);
                }
            }
        }

        return $errors;
    }
}
