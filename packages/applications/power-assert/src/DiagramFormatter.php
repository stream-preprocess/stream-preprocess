<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert;

use function array_is_list;
use function array_key_exists;
use function function_exists;
use function get_object_vars;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_encode;
use function mb_str_split;
use function mb_strimwidth;
use function mb_strwidth;
use function rtrim;
use function str_contains;
use function str_split;
use function strlen;
use function substr;
use function usort;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Formats power-assert failure diagrams in the style of power-assert-js.
 *
 * @phpstan-type capture_entry = array{column: int, kind: 'var'|'expr'|'root', key: int|string}
 * @phpstan-type assert_metadata = array{expression: string, captures: list<capture_entry>}
 */
final readonly class DiagramFormatter
{
    public const string RESULT_VARIABLE = "\0result";

    private const int MAX_STRING_WIDTH = 60;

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
            self::appendCapturedList($lines, $captured);

            return implode("\n", $lines);
        }

        $prefix = 'assert(';
        $lines[] = $prefix . $metadata['expression'] . ')';

        // Multi-line expressions cannot align single-line column diagrams reliably; fall back to a key/value list.
        if (str_contains($metadata['expression'], "\n")) {
            if ($captured !== []) {
                $lines[] = '';
                self::appendCapturedList($lines, $captured);
            }

            return implode("\n", $lines);
        }

        $prefixWidth = self::displayWidth($prefix);
        $resultBucket = $captured[self::RESULT_VARIABLE] ?? [];
        $resultMap = is_array($resultBucket) ? $resultBucket : [];

        /** @var list<array{column: int, text: string, width: int}> $entries */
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
            $text = self::formatValue($value);
            $entries[] = [
                'column' => $prefixWidth + $capture['column'],
                'text' => $text,
                'width' => self::displayWidth($text),
            ];
        }

        if ($entries === []) {
            return implode("\n", $lines);
        }

        // Sort right-to-left so rightmost values sit on higher rows without colliding.
        usort($entries, static fn (array $a, array $b): int => $b['column'] <=> $a['column']);

        // First connector row showing vertical bars for every captured column.
        $lines[] = self::renderConnectorLine($entries);

        /** @var list<array{column: int, text: string, width: int}> $remaining */
        $remaining = $entries;
        while ($remaining !== []) {
            /** @var list<array{column: int, text: string, width: int}> $rowItems */
            $rowItems = [];
            /** @var list<array{column: int, text: string, width: int}> $nextRemaining */
            $nextRemaining = [];
            $occupiedStart = null;

            foreach ($remaining as $entry) {
                $end = $entry['column'] + $entry['width'];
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

    public static function displayWidth(string $text): int
    {
        if (function_exists('mb_strwidth')) {
            return mb_strwidth($text, 'UTF-8');
        }

        return strlen($text);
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
            $truncated = self::truncateString($value, self::MAX_STRING_WIDTH);
            $encoded = json_encode($truncated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            return $encoded !== false ? $encoded : '""';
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
     * @param list<string> $lines
     * @param array<string, mixed> $captured
     */
    private static function appendCapturedList(array &$lines, array $captured): void
    {
        foreach ($captured as $key => $value) {
            if ($key === self::RESULT_VARIABLE && is_array($value)) {
                foreach ($value as $exprKey => $exprValue) {
                    $lines[] = '  [' . $exprKey . '] => ' . self::formatValue($exprValue);
                }
            } else {
                $lines[] = '  $' . $key . ' => ' . self::formatValue($value);
            }
        }
    }

    private static function truncateString(string $value, int $maxWidth): string
    {
        if (function_exists('mb_strimwidth')) {
            if (mb_strwidth($value, 'UTF-8') > $maxWidth) {
                return mb_strimwidth($value, 0, $maxWidth, '...', 'UTF-8');
            }

            return $value;
        }

        return strlen($value) > $maxWidth
            ? substr($value, 0, $maxWidth - 3) . '...'
            : $value;
    }

    /**
     * @param list<array{column: int, text: string, width: int}> $entries
     */
    private static function renderConnectorLine(array $entries): string
    {
        $maxCol = 0;
        foreach ($entries as $entry) {
            if ($entry['column'] > $maxCol) {
                $maxCol = $entry['column'];
            }
        }
        $cells = [];
        for ($i = 0; $i <= $maxCol; ++$i) {
            $cells[$i] = ' ';
        }
        foreach ($entries as $entry) {
            $cells[$entry['column']] = '|';
        }

        return rtrim(implode('', $cells));
    }

    /**
     * @param list<array{column: int, text: string, width: int}> $rowItems
     * @param list<array{column: int, text: string, width: int}> $pending
     */
    private static function renderValueRow(array $rowItems, array $pending): string
    {
        $maxEnd = 0;
        foreach ($rowItems as $item) {
            $end = $item['column'] + $item['width'];
            if ($end > $maxEnd) {
                $maxEnd = $end;
            }
        }
        foreach ($pending as $item) {
            if ($item['column'] + 1 > $maxEnd) {
                $maxEnd = $item['column'] + 1;
            }
        }

        $cells = [];
        for ($i = 0; $i < $maxEnd; ++$i) {
            $cells[$i] = ' ';
        }
        foreach ($pending as $item) {
            $cells[$item['column']] = '|';
        }
        foreach ($rowItems as $item) {
            $cursor = $item['column'];
            $chars = function_exists('mb_str_split') ? mb_str_split($item['text'], 1, 'UTF-8') : str_split($item['text']);
            foreach ($chars as $char) {
                $charWidth = self::displayWidth($char);
                if ($charWidth <= 0) {
                    continue;
                }
                $cells[$cursor] = $char;
                for ($pad = 1; $pad < $charWidth; ++$pad) {
                    $cells[$cursor + $pad] = '';
                }
                $cursor += $charWidth;
            }
        }

        return rtrim(implode('', $cells));
    }
}
