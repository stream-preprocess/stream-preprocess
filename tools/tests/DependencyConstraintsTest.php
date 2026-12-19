<?php

declare(strict_types=1);

namespace StreamPreprocess\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function implode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

require_once __DIR__ . '/../DependencyConstraints.php';

final class DependencyConstraintsTest extends TestCase
{
    /**
     * @param array<string, string> $root
     * @param list<array{name: string, require: array<string, string>}> $packages
     * @param list<string> $expected
     */
    #[DataProvider('constraintCases')]
    public function testConstraints(array $root, array $packages, array $expected): void
    {
        $this->assertSame($expected, DependencyConstraints::check($root, $packages));
    }

    /**
     * @return iterable<string, list{array<string, string>, list<array{name: string, require: array<string, string>}>, list<string>}>
     */
    public static function constraintCases(): iterable
    {
        yield 'matching external and internal dependencies' => [
            [
                'php' => '^8.3',
                'ext-tokenizer' => '*',
                'nikic/php-parser' => '^5.0',
                'other/tool' => '^1.0',
            ],
            [
                [
                    'name' => 'example/core',
                    'require' => [
                        'php' => '^8.3',
                    ],
                ],
                [
                    'name' => 'example/bridge',
                    'require' => [
                        'php' => '^8.3',
                        'example/core' => '^1.0',
                        'ext-tokenizer' => '*',
                        'nikic/php-parser' => '^5.0',
                    ],
                ],
            ],
            [],
        ];
        yield 'missing platform requirement' => [
            [
                'php' => '^8.3',
            ],
            [[
                'name' => 'example/one',
                'require' => [
                    'ext-tokenizer' => '*',
                ],
            ]],
            ['example/one requires ext-tokenizer (*), but it is missing from the root require.'],
        ];
        yield 'different version constraint' => [
            [
                'nikic/php-parser' => '^5.0',
            ],
            [[
                'name' => 'example/one',
                'require' => [
                    'nikic/php-parser' => '^6.0',
                ],
            ]],
            ['example/one requires nikic/php-parser (^6.0), but the root requires ^5.0.'],
        ];
        yield 'same vendor does not make a dependency internal' => [
            [],
            [[
                'name' => 'stream-preprocess/one',
                'require' => [
                    'stream-preprocess/unknown' => '^1.0',
                ],
            ]],
            ['stream-preprocess/one requires stream-preprocess/unknown (^1.0), but it is missing from the root require.'],
        ];
        yield 'requirements from each package are checked' => [
            [
                'php' => '^8.3',
            ],
            [
                [
                    'name' => 'example/one',
                    'require' => [
                        'php' => '^8.3',
                    ],
                ],
                [
                    'name' => 'example/two',
                    'require' => [
                        'php' => '^8.4',
                    ],
                ],
            ],
            ['example/two requires php (^8.4), but the root requires ^8.3.'],
        ];
    }

    public function testCommandDetectsMissingAndMismatchedRequirements(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'composer-dependencies-');
        $this->assertNotFalse($root);
        unlink($root);
        mkdir($root);
        mkdir($root . '/packages');
        mkdir($root . '/packages/core');
        mkdir($root . '/packages/core/example');
        $packagePath = $root . '/packages/core/example/composer.json';
        try {
            file_put_contents($root . '/composer.json', json_encode([
                'name' => 'example/root',
                'require' => [
                    'php' => '^8.3',
                ],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($packagePath, json_encode([
                'name' => 'example/package',
                'require' => [
                    'php' => '^8.4',
                    'ext-tokenizer' => '*',
                ],
            ], JSON_THROW_ON_ERROR));
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/check-composer-dependencies.php') . ' ' . escapeshellarg($root) . ' 2>&1';
            $output = [];
            exec($command, $output, $status);
            $this->assertSame(1, $status);
            $this->assertCount(2, $output);
            $this->assertStringContainsString('example/package requires php (^8.4), but the root requires ^8.3.', implode("\n", $output));
            $this->assertStringContainsString('example/package requires ext-tokenizer (*), but it is missing from the root require.', implode("\n", $output));
        } finally {
            unlink($packagePath);
            unlink($root . '/composer.json');
            rmdir($root . '/packages/core/example');
            rmdir($root . '/packages/core');
            rmdir($root . '/packages');
            rmdir($root);
        }
    }
}
