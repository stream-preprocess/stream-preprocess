# stream-preprocess/power-assert

A minimal Power Assert macro and PHPUnit extension powered by `stream-preprocess/pipeline` and `stream-preprocess/php-parser-bridge`, inspired by [power-assert-js/power-assert](https://github.com/power-assert-js/power-assert).

## Overview

Use `PowerAssertTrait` in your PHPUnit `TestCase` to call `$this->assert($expr, 'message')`:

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

When preprocessed by `PowerAssertTransformer`, the call is expanded into inline sub-expression captures and `compact()`:

```php
$this->assert(
    $foo === (${"\0result"}["\0bar->buz\00"] = $bar->buz),
    'message',
    compact('foo', 'bar', "\0result"),
    [/* expression & column metadata */],
);
```

On failure, PHPUnit displays a power-assert diagram:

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

## PHPUnit Extension Setup

Register `PowerAssertExtension` in `phpunit.xml`:

```xml
<extensions>
    <bootstrap class="StreamPreprocess\PowerAssert\PHPUnit\PowerAssertExtension">
        <parameter name="suffix" value="Test.php"/>
    </bootstrap>
</extensions>
```

## Standalone Pipeline Usage

```php
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\PowerAssert\PowerAssertTransformer;

$pipeline = AstBridge::register(new Pipeline());
$pipeline->transform(new PowerAssertTransformer(), Priority::Instrument, Pattern::ext('php'));
```

## License

Licensed under the [MIT License](LICENSE).
