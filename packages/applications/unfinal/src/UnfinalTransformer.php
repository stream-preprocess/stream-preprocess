<?php

declare(strict_types=1);

namespace StreamPreprocess\Unfinal;

use PhpParser\NodeTraverser;
use RuntimeException;
use StreamPreprocess\PhpParserBridge\AstDocument;
use StreamPreprocess\Pipeline\StreamResponse;
use StreamPreprocess\Pipeline\TransformerInterface;
use StreamPreprocess\Unfinal\Internal\StreamWriter;
use StreamPreprocess\Unfinal\Internal\UnfinalVisitor;
use Throwable;
use function count;
use function fclose;
use function fopen;
use function in_array;
use function is_array;
use function rewind;
use function str_repeat;
use function stream_get_contents;
use function strlen;
use function token_get_all;

final readonly class UnfinalTransformer implements TransformerInterface
{
    public function transform(StreamResponse $response): StreamResponse
    {
        $document = $response->getAttribute('stream-preprocess.php-parser-bridge.ast');
        if ($document instanceof AstDocument) {
            (new NodeTraverser(new UnfinalVisitor($document)))->traverse($document->nodes());

            return $response;
        }
        $source = stream_get_contents($response->getStream());
        if ($source === false) {
            throw new RuntimeException('Unable to read source.');
        }
        $tokens = token_get_all($source);
        $output = '';
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                $output .= $token;
                continue;
            }
            $output .= $token[0] === T_FINAL && $this->isModifier($tokens, $index)
                ? str_repeat(' ', strlen($token[1])) : $token[1];
        }
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Unable to create transformed stream.');
        }
        try {
            StreamWriter::writeAll($stream, $output);
            if (!rewind($stream)) {
                throw new RuntimeException('Unable to rewind transformed stream.');
            }
        } catch (Throwable $error) {
            fclose($stream);
            throw $error;
        }

        return $response->withResource($stream);
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param int<0, max> $index
     */
    private function isModifier(array $tokens, int $index): bool
    {
        $count = count($tokens);
        for ($next = $index + 1; $next < $count; ++$next) {
            $token = $tokens[$next];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) && in_array($token[0], [T_CLASS, T_FUNCTION, T_CONST, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_ABSTRACT, T_READONLY, T_STATIC, T_VAR], true);
        }

        return false;
    }
}
