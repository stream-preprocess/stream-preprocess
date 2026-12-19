# stream-preprocess/php-parser-bridge

A shared, lazily parsed PHP AST for `stream-preprocess/pipeline`, backed by nikic/php-parser 5.

## Installation

Requires PHP 8.3 or later.

Until this package is published on Packagist, add both distribution repositories to your project's root Composer configuration and explicitly require their development branches:

```sh
composer config repositories.stream-preprocess-pipeline vcs https://github.com/stream-preprocess/pipeline.git
composer config repositories.stream-preprocess-php-parser-bridge vcs https://github.com/stream-preprocess/php-parser-bridge.git
composer require stream-preprocess/pipeline:dev-master stream-preprocess/php-parser-bridge:dev-master
```

After publication, install a released version with:

```sh
composer require stream-preprocess/php-parser-bridge
```

## Usage

```php
use StreamPreprocess\PhpParserBridge\AstMiddleware;
use StreamPreprocess\PhpParserBridge\AstTransformer;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;

$phpFiles = Pattern::ext('php');
Pipe::middleware(new AstMiddleware(), pattern: $phpFiles);
Pipe::transform(new AstTransformer(), Priority::Macro, $phpFiles);
// Register AST consumers after AstTransformer and before the middleware returns.
```

`AstTransformer` attaches an `AstDocument` under `AstDocument::ATTRIBUTE`. The document reads and parses the source only when `nodes()` is called, and returns the same mutable nodes to each consumer. A consumer that modifies them must call `markDirty()`. `AstMiddleware` renders a dirty document once after the downstream pipeline returns, preserving the original formatting where php-parser can. An unchanged document leaves the original response and stream intact.

Parsing requires a seekable source stream. Its position is restored after reading, and parsing errors propagate to the caller. The shared attribute and dirty-state protocol are experimental.

## Documentation

- [Architecture](https://github.com/stream-preprocess/stream-preprocess/blob/master/docs/architecture.md) — package relationships and the direction of the ecosystem.

## Development

See the monorepo's [contributing guide](https://github.com/stream-preprocess/stream-preprocess/blob/master/CONTRIBUTING.md) for setup and development instructions.

## License

Licensed under the [MIT License](LICENSE).
