<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use function array_is_list;
use function array_key_exists;
use function get_object_vars;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_encode;
use function rtrim;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function usort;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Formats power-assert failure diagrams in the style of power-assert-js.
 *
 * @phpstan-type capture_entry = array{column: int, kind: 'var'|'expr'|'root', key: string}
 * @phpstan-type assert_metadata = array{expression: string, captures: list<capture_entry>}
 */
final readonly class DiagramFormatter
{
    public const string RESULT_VARIABLE = "\0result";

    private const int MAX_STRING_LENGTH = 60;

    private const int MAX_DEPTH = 2;

    /**
     * @param array<string, mixed> $captured
     * @phpstan-param assert_metadata|null $metadata
     */
    public static function format(
        mixed $condition,
        string $message = '',
        array $captured = [],
        ?array $metadata = null,
    ): string {
        $lines = [];
        if ($message !== '') {
            $lines[] = $message;
            $lines[] = '';
        }

        if ($metadata === null) {
            if ($captured === []) {
                return $message !== '' ? $message : 'Assertion failed: ' . self::formatValue($condition);
            }
            $lines[] = 'Assertion failed (' . self::formatValue($condition) . ')';
            foreach ($captured as $key => $value) {
                if ($key === self::RESULT_VARIABLE && is_array($value)) {
                    foreach ($value as $exprKey => $exprValue) {
                        $lines[] = '  ' . self::cleanResultKey((string)$exprKey) . ' => ' . self::formatValue($exprValue);
                    }
                } else {
                    $lines[] = '  $' . $key . ' => ' . self::formatValue($value);
                }
            }

            return implode("\n", $lines);
        }

        $prefix = 'assert(';
        $prefixLength = strlen($prefix);
        $lines[] = $prefix . $metadata['expression'] . ')';

        $resultBucket = $captured[self::RESULT_VARIABLE] ?? [];
        $resultMap = is_array($resultBucket) ? $resultBucket : [];

        /** @var list<array{column: int, text: string}> $entries */
        $entries = [];
        foreach ($metadata['captures'] as $capture) {
            $value = null;
            $hasValue = false;
            if ($capture['kind'] === 'root') {
                $value = $condition;
                $hasValue = true;
            } elseif ($capture['kind'] === 'var') {
                if (array_key_exists($capture['key'], $captured)) {
                    $value = $captured[$capture['key']];
                    $hasValue = true;
                }
            } elseif (array_key_exists($capture['key'], $resultMap)) {
                $value = $resultMap[$capture['key']];
                $hasValue = true;
            }
            if (!$hasValue) {
                continue;
            }
            $entries[] = [
                'column' => $prefixLength + $capture['column'],
                'text' => self::formatValue($value),
            ];
        }

        if ($entries === []) {
            return implode("\n", $lines);
        }

        // Sort right-to-left so rightmost values sit on higher rows without colliding.
        usort($entries, static fn (array $a, array $b): int => $b['column'] <=> $a['column']);

        // First connector row showing vertical bars for every captured column.
        $lines[] = self::renderConnectorLine($entries);

        /** @var list<array{column: int, text: string}> $remaining */
        $remaining = $entries;
        while ($remaining !== []) {
            /** @var list<array{column: int, text: string}> $rowItems */
            $rowItems = [];
            /** @var list<array{column: int, text: string}> $nextRemaining */
            $nextRemaining = [];
            $occupiedStart = null;

            foreach ($remaining as $entry) {
                $end = $entry['column'] + strlen($entry['text']);
                if ($occupiedStart === null || $end + 1 <= $occupiedStart) {
                    $rowItems[] = $entry;
                    $occupiedStart = $entry['column'];
                } else {
                    $nextRemaining[] = $entry;
                    if ($entry['column'] < $occupiedStart) {
                        $occupiedStart = $entry['column'];
                    }
                }
            }

            $lines[] = self::renderValueRow($rowItems, $nextRemaining);
            $remaining = $nextRemaining;
        }

        return implode("\n", $lines);
    }

    public static function formatValue(mixed $value, int $depth = 0): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if (is_string($value)) {
            $truncated = strlen($value) > self::MAX_STRING_LENGTH
                ? substr($value, 0, self::MAX_STRING_LENGTH - 3) . '...'
                : $value;
            $encoded = json_encode($truncated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : '"' . $truncated . '"';
        }
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '#Array#';
            }
            $parts = [];
            if (array_is_list($value)) {
                foreach ($value as $item) {
                    $parts[] = self::formatValue($item, $depth + 1);
                }
            } else {
                foreach ($value as $k => $v) {
                    $parts[] = self::formatValue($k, $depth + 1) . '=>' . self::formatValue($v, $depth + 1);
                }
            }

            return '[' . implode(',', $parts) . ']';
        }
        if (is_object($value)) {
            $class = $value::class;
            if ($depth >= self::MAX_DEPTH) {
                return '#' . $class . '#';
            }
            $props = [];
            foreach (get_object_vars($value) as $propName => $propValue) {
                $props[] = $propName . ':' . self::formatValue($propValue, $depth + 1);
            }

            return $class . '{' . implode(',', $props) . '}';
        }

        return '#Resource#';
    }

    /**
     * @param list<array{column: int, text: string}> $entries
     */
    private static function renderConnectorLine(array $entries): string
    {
        $maxCol = 0;
        foreach ($entries as $entry) {
            if ($entry['column'] > $maxCol) {
                $maxCol = $entry['column'];
            }
        }
        $buffer = str_repeat(' ', $maxCol + 1);
        foreach ($entries as $entry) {
            $buffer[$entry['column']] = '|';
        }

        return rtrim($buffer);
    }

    /**
     * @param list<array{column: int, text: string}> $rowItems
     * @param list<array{column: int, text: string}> $pending
     */
    private static function renderValueRow(array $rowItems, array $pending): string
    {
        $maxEnd = 0;
        foreach ($rowItems as $item) {
            $end = $item['column'] + strlen($item['text']);
            if ($end > $maxEnd) {
                $maxEnd = $end;
            }
        }
        foreach ($pending as $item) {
            if ($item['column'] + 1 > $maxEnd) {
                $maxEnd = $item['column'] + 1;
            }
        }
        $buffer = str_repeat(' ', $maxEnd);
        foreach ($pending as $item) {
            $buffer[$item['column']] = '|';
        }
        foreach ($rowItems as $item) {
            $text = $item['text'];
            $length = strlen($text);
            for ($i = 0; $i < $length; ++$i) {
                $buffer[$item['column'] + $i] = $text[$i];
            }
        }

        return rtrim($buffer);
    }

    private static function cleanResultKey(string $key): string
    {
        return str_replace("\0", '', $key);
    }
}
