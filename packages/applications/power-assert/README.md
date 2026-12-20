# stream-preprocess/power-assert

A minimal Power Assert macro and PHPUnit extension powered by `stream-preprocess/pipeline` and `stream-preprocess/php-parser-bridge`, inspired by [power-assert-js/power-assert](https://github.com/power-assert-js/power-assert).

## Overview

Use `PowerAssertTrait` in your PHPUnit `TestCase` to write plain expressions with `$this->assert($expr, 'message')`:

```php
use PHPUnit\Framework\TestCase;
use StreamPreprocess\PowerAssert\PowerAssertTrait;

final class ExampleTest extends TestCase
{
    use PowerAssertTrait;

    public function testComparison(): void
    {
        $foo = 'hello';
        $bar = (object) ['buz' => 'world'];

        $this->assert($foo === $bar->buz, 'message');
    }
}
```

When preprocessed by `PowerAssertTransformer` (using the shared `AstDocument` from `stream-preprocess/php-parser-bridge`), the call is expanded into inline sub-expression captures stored in an isolated NUL-prefixed bucket variable (`${"\x00result"}`) with integer capture indices, passed alongside `compact()` and expression metadata:

```php
$this->assert(
    $foo === ${"\x00result"}[0] = $bar->buz,
    'message',
    @\compact('foo', 'bar', "\x00result"),
    [/* expression text & column/key capture map */],
);
```

On failure, PHPUnit displays a `power-assert-js`-style diagram:

```text
message

assert($foo === $bar->buz)
       |    |   |     |
       |    |   |     "world"
       |    |   stdClass{buz:"world"}
       |    false
       "hello"
```

Without preprocessing, `PowerAssertTrait::assert()` still works as a plain truthy PHPUnit assertion (`power-assert - power = assert`).

## Supported Expressions & Semantics

- **Captured expressions**: simple local variables (via `@\compact()`), property fetches (`->`, `?->`), method calls (`->`, `?->`), static calls (`::`), function calls, array index accesses (`$a[$i]`), binary operators, ternary operators (`?:`), and boolean negation (`!`). Direct property/array arguments to calls (such as `sort($obj->ary)`) are left unwrapped to preserve PHP by-reference call semantics.
- **Short-circuit preservation**: short-circuit operators (`&&`, `||`, `and`, `or`, `??`, `?:`) keep their native PHP evaluation order. Unevaluated sub-expressions are never executed and are omitted from the failure diagram; when a short-circuit branch contains captured sub-expressions, `${"\x00result"}` is initialized to `[]` beforehand.
- **Named arguments & idempotency**: named `condition` / `message` arguments are resolved properly; calls with more than two arguments, unknown/internal named arguments (`captured`, `metadata`), or receivers other than `$this` are left untouched.
- **Multibyte & multi-line fallback**: diagrams align using UTF-8 display width; multi-line expressions fall back to a key/value list rather than a misaligned single-line diagram.
- **Standalone / fallback**: if `PowerAssertTransformer` runs without an attached `AstDocument`, it leaves the response unchanged.

## PHPUnit Extension Setup

Register `PowerAssertExtension` in `phpunit.xml`:

```xml
<extensions>
    <bootstrap class="StreamPreprocess\PowerAssert\PHPUnit\PowerAssertExtension">
        <parameter name="suffix" value="Test.php"/>
    </bootstrap>
</extensions>
```

Without the `suffix` parameter, `Pattern::suffix('Test.php')` is used by default to avoid eagerly parsing `vendor/` files.

## Standalone Pipeline Usage

`PowerAssertTransformer` is runner-agnostic and works with `Pipe`, `BuildRunner`, and `AutoloaderRunner`:

```php
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\PowerAssert\PowerAssertTransformer;

$pipeline = AstBridge::register(new Pipeline());
$pipeline->transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));
```

## Documentation

- [Shared AST Contract](https://github.com/stream-preprocess/stream-preprocess/blob/master/packages/integrations/php-parser-bridge/docs/contract.md) — shared `AstDocument` and `AstBridge` protocol.
- [Architecture](https://github.com/stream-preprocess/stream-preprocess/blob/master/docs/architecture.md) — monorepo package relationships.

## Support

Report bugs and request features in the [monorepo issue tracker](https://github.com/stream-preprocess/stream-preprocess/issues). For security vulnerabilities, see the [security policy](https://github.com/stream-preprocess/.github/blob/master/SECURITY.md).

## License

Licensed under the [MIT License](LICENSE).
