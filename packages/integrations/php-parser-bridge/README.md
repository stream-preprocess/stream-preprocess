# stream-preprocess/php-parser-bridge

A shared, lazily parsed PHP AST for `stream-preprocess/pipeline`, backed by nikic/php-parser 5.

## Installation

Requires PHP 8.3 or later.

Install the package with Composer:

```sh
composer require stream-preprocess/php-parser-bridge
```

## Usage

```php
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\Pipeline;

$pipeline = AstBridge::register(new Pipeline());
// Register AST consumers (Macro, Normal, Instrument, Final) on $pipeline.
```

For process-global `Pipe` registration, use `AstBridge::registerGlobal()` (or register `AstMiddleware` and `AstTransformer` individually with custom priorities/patterns).

`AstTransformer` attaches an `AstDocument` under `AstDocument::ATTRIBUTE`. The document reads and parses the source lazily when `nodes()`, `traverse()`, or `render()` is called, and returns the same mutable nodes to each consumer. Consumers that mutate nodes in place call `markDirty()`; structural changes can use `replaceNodes()` or `traverse()`. `AstMiddleware` renders a dirty document once after downstream transformers return, calls `markClean()`, and preserves original formatting where php-parser can. An unchanged document leaves the original response and stream intact.

Parsing requires a seekable source stream. Its position is restored after reading, and parsing errors propagate to the caller. See [Shared AST Contract](docs/contract.md) for the full attribute, dirty-state, ordering, and raw-stream coexistence rules.

## Documentation

- [Shared AST Contract](docs/contract.md) — attribute key, `AstBridge` ordering, `AstDocument` mutation/dirty-state protocol, and coexistence with raw-stream transformers.
- [Architecture](https://github.com/stream-preprocess/stream-preprocess/blob/master/docs/architecture.md) — package relationships and the direction of the ecosystem.

## Support

Report bugs and request features in the [monorepo issue tracker](https://github.com/stream-preprocess/stream-preprocess/issues). For security vulnerabilities, see the [security policy](https://github.com/stream-preprocess/.github/blob/master/SECURITY.md).

## Development

See the monorepo's [contributing guide](https://github.com/stream-preprocess/stream-preprocess/blob/master/CONTRIBUTING.md) for setup and development instructions.

## License

Licensed under the [MIT License](LICENSE).
