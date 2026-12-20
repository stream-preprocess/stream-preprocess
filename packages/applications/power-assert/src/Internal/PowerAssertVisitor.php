<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert\Internal;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use StreamPreprocess\PowerAssert\DiagramFormatter;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function strpos;
use function substr;

/**
 * Rewrites `$this->assert($expr[, $message])` calls into power-assert form:
 * `$this->assert(<instrumented expr>, $message, @\compact(...), <metadata>)`.
 *
 * @internal
 */
final class PowerAssertVisitor extends NodeVisitorAbstract
{
    private const int PREFIX_LENGTH = 6; // strlen('<?php ')

    private int $captureCounter = 0;

    private readonly Standard $printer;

    private readonly Parser $parser;

    public function __construct()
    {
        $this->printer = new Standard();
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    public function leaveNode(Node $node): ?Node
    {
        if (!$node instanceof Expr\MethodCall) {
            return null;
        }
        if (!$node->var instanceof Expr\Variable || $node->var->name !== 'this') {
            return null;
        }
        if (!$node->name instanceof Identifier || $node->name->toString() !== 'assert') {
            return null;
        }
        $extracted = $this->extractConditionAndMessage($node->args);
        if ($extracted === null) {
            return null;
        }
        [$conditionExpr, $messageExpr] = $extracted;

        $expressionText = $this->printer->prettyPrintExpr($conditionExpr);
        $parsedExpr = $this->parseSingleExpression($expressionText);
        if ($parsedExpr === null) {
            return null;
        }

        /** @var list<string> $varNames */
        $varNames = [];
        /** @var list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures */
        $captures = [];
        $hasResultBucket = false;
        $hasShortCircuit = false;

        $rewritten = $this->instrument(
            $parsedExpr,
            $expressionText,
            true,
            false,
            true,
            $varNames,
            $captures,
            $hasResultBucket,
            $hasShortCircuit,
        );

        if ($hasResultBucket && $hasShortCircuit) {
            $rewritten = new Expr\Ternary(
                new Expr\Assign($this->resultVariableNode(), new Expr\Array_([])),
                new Expr\ConstFetch(new Name('false')),
                $rewritten,
            );
        }

        $compactArgs = [];
        foreach ($varNames as $varName) {
            $compactArgs[] = new Arg(new Scalar\String_($varName));
        }
        if ($hasResultBucket) {
            $compactArgs[] = new Arg($this->doubleQuotedString(DiagramFormatter::RESULT_VARIABLE));
        }

        $capturedArg = $compactArgs !== []
            ? new Expr\ErrorSuppress(new Expr\FuncCall(new Name\FullyQualified('compact'), $compactArgs))
            : new Expr\Array_([]);

        $metadataArg = $this->buildMetadataAst($expressionText, $captures);

        return new Expr\MethodCall(
            $node->var,
            $node->name,
            [
                new Arg($rewritten),
                new Arg($messageExpr),
                new Arg($capturedArg),
                new Arg($metadataArg),
            ],
            $node->getAttributes(),
        );
    }

    /**
     * @param array<Node> $args
     * @return list{Expr, Expr}|null
     */
    private function extractConditionAndMessage(array $args): ?array
    {
        $argCount = count($args);
        if ($argCount < 1 || $argCount > 2) {
            return null;
        }

        $condition = null;
        $message = null;
        $hasNamed = false;

        foreach ($args as $index => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                return null;
            }
            if ($arg->name !== null) {
                $hasNamed = true;
                $name = $arg->name->toString();
                if ($name === 'condition') {
                    if ($condition !== null) {
                        return null;
                    }
                    $condition = $arg->value;
                } elseif ($name === 'message') {
                    if ($message !== null) {
                        return null;
                    }
                    $message = $arg->value;
                } else {
                    return null;
                }
            } else {
                if ($hasNamed) {
                    return null;
                }
                if ($index === 0) {
                    $condition = $arg->value;
                } elseif ($index === 1) {
                    $message = $arg->value;
                }
            }
        }

        if ($condition === null) {
            return null;
        }

        return [$condition, $message ?? new Scalar\String_('')];
    }

    /**
     * @param list<string> $varNames
     * @param list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures
     */
    private function instrument(
        Expr $expr,
        string $source,
        bool $isRoot,
        bool $inShortCircuitBranch,
        bool $allowWrap,
        array &$varNames,
        array &$captures,
        bool &$hasResultBucket,
        bool &$hasShortCircuit,
    ): Expr {
        if ($expr instanceof Expr\Variable) {
            if (is_string($expr->name) && $expr->name !== 'this') {
                if (!in_array($expr->name, $varNames, true)) {
                    $varNames[] = $expr->name;
                }
                $captures[] = [
                    'column' => $this->columnOf($expr, $source),
                    'kind' => 'var',
                    'key' => $expr->name,
                ];
            }

            return $expr;
        }

        if ($expr instanceof Expr\BinaryOp) {
            $isShortCircuitOp = $expr instanceof Expr\BinaryOp\BooleanAnd
                || $expr instanceof Expr\BinaryOp\BooleanOr
                || $expr instanceof Expr\BinaryOp\LogicalAnd
                || $expr instanceof Expr\BinaryOp\LogicalOr
                || $expr instanceof Expr\BinaryOp\Coalesce;

            $left = $this->instrument(
                $expr->left,
                $source,
                false,
                $inShortCircuitBranch,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $right = $this->instrument(
                $expr->right,
                $source,
                false,
                $inShortCircuitBranch || $isShortCircuitOp,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );

            $operatorColumn = $this->binaryOperatorColumn($expr, $source);
            $rebuilt = clone $expr;
            $rebuilt->left = $left;
            $rebuilt->right = $right;

            if ($isRoot) {
                $captures[] = [
                    'column' => $operatorColumn,
                    'kind' => 'root',
                    'key' => 'root',
                ];

                return $rebuilt;
            }

            return $this->wrapSubExpression(
                $rebuilt,
                $operatorColumn,
                $inShortCircuitBranch,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\Ternary) {
            $cond = $this->instrument(
                $expr->cond,
                $source,
                false,
                $inShortCircuitBranch,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $if = $expr->if !== null
                ? $this->instrument(
                    $expr->if,
                    $source,
                    false,
                    true,
                    true,
                    $varNames,
                    $captures,
                    $hasResultBucket,
                    $hasShortCircuit,
                )
                : null;
            $else = $this->instrument(
                $expr->else,
                $source,
                false,
                true,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $rebuilt = clone $expr;
            $rebuilt->cond = $cond;
            $rebuilt->if = $if;
            $rebuilt->else = $else;
            $qPos = strpos($source, '?', $this->endByteOf($expr->cond));
            $column = $qPos !== false ? $this->displayColumnAtByte($source, $qPos) : $this->columnOf($expr, $source);

            return $this->wrapOrRoot(
                $rebuilt,
                $column,
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) {
            $var = $this->instrument(
                $expr->var,
                $source,
                false,
                $inShortCircuitBranch,
                $allowWrap,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $rebuilt = clone $expr;
            $rebuilt->var = $var;
            $column = $expr->name instanceof Identifier ? $this->columnOf($expr->name, $source) : $this->columnOf($expr, $source);

            return $this->wrapOrRoot(
                $rebuilt,
                $column,
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) {
            $var = $this->instrument(
                $expr->var,
                $source,
                false,
                $inShortCircuitBranch,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $args = $this->instrumentArgs($expr->args, $source, $inShortCircuitBranch, $varNames, $captures, $hasResultBucket, $hasShortCircuit);
            $rebuilt = clone $expr;
            $rebuilt->var = $var;
            $rebuilt->args = $args;
            $column = $expr->name instanceof Identifier ? $this->columnOf($expr->name, $source) : $this->columnOf($expr, $source);

            return $this->wrapOrRoot(
                $rebuilt,
                $column,
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\FuncCall) {
            $args = $this->instrumentArgs($expr->args, $source, $inShortCircuitBranch, $varNames, $captures, $hasResultBucket, $hasShortCircuit);
            $rebuilt = clone $expr;
            $rebuilt->args = $args;

            return $this->wrapOrRoot(
                $rebuilt,
                $this->columnOf($expr, $source),
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\StaticCall) {
            $args = $this->instrumentArgs($expr->args, $source, $inShortCircuitBranch, $varNames, $captures, $hasResultBucket, $hasShortCircuit);
            $rebuilt = clone $expr;
            $rebuilt->args = $args;
            $column = $expr->name instanceof Identifier ? $this->columnOf($expr->name, $source) : $this->columnOf($expr, $source);

            return $this->wrapOrRoot(
                $rebuilt,
                $column,
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            $var = $this->instrument(
                $expr->var,
                $source,
                false,
                $inShortCircuitBranch,
                $allowWrap,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $dim = $expr->dim !== null
                ? $this->instrument(
                    $expr->dim,
                    $source,
                    false,
                    $inShortCircuitBranch,
                    true,
                    $varNames,
                    $captures,
                    $hasResultBucket,
                    $hasShortCircuit,
                )
                : null;
            $rebuilt = clone $expr;
            $rebuilt->var = $var;
            $rebuilt->dim = $dim;
            $bracketPos = strpos($source, '[', $this->endByteOf($expr->var));
            $column = $bracketPos !== false ? $this->displayColumnAtByte($source, $bracketPos) : $this->columnOf($expr, $source);

            return $this->wrapOrRoot(
                $rebuilt,
                $column,
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        if ($expr instanceof Expr\BooleanNot) {
            $inner = $this->instrument(
                $expr->expr,
                $source,
                false,
                $inShortCircuitBranch,
                true,
                $varNames,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
            $rebuilt = clone $expr;
            $rebuilt->expr = $inner;

            return $this->wrapOrRoot(
                $rebuilt,
                $this->columnOf($expr, $source),
                $isRoot,
                $inShortCircuitBranch,
                $allowWrap,
                $captures,
                $hasResultBucket,
                $hasShortCircuit,
            );
        }

        return $expr;
    }

    /**
     * @template T of Node
     * @param array<T> $args
     * @param list<string> $varNames
     * @param list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures
     * @return array<T>
     */
    private function instrumentArgs(
        array $args,
        string $source,
        bool $inShortCircuitBranch,
        array &$varNames,
        array &$captures,
        bool &$hasResultBucket,
        bool &$hasShortCircuit,
    ): array {
        $result = [];
        foreach ($args as $arg) {
            if ($arg instanceof Arg) {
                $cloned = clone $arg;
                // Do not wrap lvalue arguments (PropertyFetch / ArrayDimFetch) directly,
                // because the callee might accept them by reference (e.g. sort($obj->ary)).
                $isPotentialByRefLvalue = $arg->value instanceof Expr\PropertyFetch
                    || $arg->value instanceof Expr\ArrayDimFetch;
                $cloned->value = $this->instrument(
                    $arg->value,
                    $source,
                    false,
                    $inShortCircuitBranch,
                    !$isPotentialByRefLvalue,
                    $varNames,
                    $captures,
                    $hasResultBucket,
                    $hasShortCircuit,
                );
                $result[] = $cloned;
            } else {
                $result[] = $arg;
            }
        }

        return $result;
    }

    /**
     * @param list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures
     */
    private function wrapOrRoot(
        Expr $rebuilt,
        int $column,
        bool $isRoot,
        bool $inShortCircuitBranch,
        bool $allowWrap,
        array &$captures,
        bool &$hasResultBucket,
        bool &$hasShortCircuit,
    ): Expr {
        if ($isRoot) {
            $captures[] = [
                'column' => $column,
                'kind' => 'root',
                'key' => 'root',
            ];

            return $rebuilt;
        }
        if (!$allowWrap) {
            return $rebuilt;
        }

        return $this->wrapSubExpression(
            $rebuilt,
            $column,
            $inShortCircuitBranch,
            $captures,
            $hasResultBucket,
            $hasShortCircuit,
        );
    }

    /**
     * @param list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures
     * @param-out true $hasResultBucket
     */
    private function wrapSubExpression(
        Expr $rebuilt,
        int $column,
        bool $inShortCircuitBranch,
        array &$captures,
        bool &$hasResultBucket,
        bool &$hasShortCircuit,
    ): Expr {
        $key = $this->captureCounter++;
        $hasResultBucket = true;
        if ($inShortCircuitBranch) {
            $hasShortCircuit = true;
        }

        $captures[] = [
            'column' => $column,
            'kind' => 'expr',
            'key' => $key,
        ];

        return new Expr\Assign(
            new Expr\ArrayDimFetch(
                $this->resultVariableNode(),
                new Scalar\Int_($key),
            ),
            $rebuilt,
        );
    }

    private function resultVariableNode(): Expr\Variable
    {
        return new Expr\Variable($this->doubleQuotedString(DiagramFormatter::RESULT_VARIABLE));
    }

    private function doubleQuotedString(string $value): Scalar\String_
    {
        return new Scalar\String_($value, [
            'kind' => Scalar\String_::KIND_DOUBLE_QUOTED,
        ]);
    }

    private function parseSingleExpression(string $expressionText): ?Expr
    {
        $stmts = $this->parser->parse('<?php ' . $expressionText . ';');
        if ($stmts === null || !isset($stmts[0]) || !$stmts[0] instanceof Expression) {
            return null;
        }

        return $stmts[0]->expr;
    }

    private function columnOf(Node $node, string $source): int
    {
        $pos = $node->getStartFilePos();
        $byteOffset = $pos >= self::PREFIX_LENGTH ? $pos - self::PREFIX_LENGTH : 0;

        return $this->displayColumnAtByte($source, $byteOffset);
    }

    private function endByteOf(Node $node): int
    {
        $pos = $node->getEndFilePos();

        return $pos >= self::PREFIX_LENGTH ? $pos - self::PREFIX_LENGTH + 1 : 0;
    }

    private function displayColumnAtByte(string $source, int $byteOffset): int
    {
        if ($byteOffset <= 0) {
            return 0;
        }

        return DiagramFormatter::displayWidth(substr($source, 0, $byteOffset));
    }

    private function binaryOperatorColumn(Expr\BinaryOp $expr, string $source): int
    {
        $sigil = $expr->getOperatorSigil();
        $searchStart = $this->endByteOf($expr->left);
        $found = strpos($source, $sigil, $searchStart);

        return $this->displayColumnAtByte($source, $found !== false ? $found : $searchStart);
    }

    /**
     * @param list<array{column: int, kind: 'var'|'expr'|'root', key: int|string}> $captures
     */
    private function buildMetadataAst(string $expressionText, array $captures): Expr\Array_
    {
        $captureItems = [];
        foreach ($captures as $capture) {
            $captureItems[] = new ArrayItem(new Expr\Array_([
                new ArrayItem(new Scalar\Int_($capture['column']), new Scalar\String_('column')),
                new ArrayItem(new Scalar\String_($capture['kind']), new Scalar\String_('kind')),
                new ArrayItem(
                    is_int($capture['key']) ? new Scalar\Int_($capture['key']) : new Scalar\String_($capture['key']),
                    new Scalar\String_('key'),
                ),
            ]));
        }

        return new Expr\Array_([
            new ArrayItem(new Scalar\String_($expressionText), new Scalar\String_('expression')),
            new ArrayItem(new Expr\Array_($captureItems), new Scalar\String_('captures')),
        ]);
    }
}
