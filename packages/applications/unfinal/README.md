# stream-preprocess/unfinal

A pipeline transformer that removes `final` modifiers from PHP classes, methods and constants while preserving other source text.

## Installation

Requires PHP 8.3 or later with the tokenizer extension.

Until this package is published on Packagist, add both distribution repositories to your project's root Composer configuration and explicitly require their development branches:

```sh
composer config repositories.stream-preprocess-pipeline vcs https://github.com/stream-preprocess/pipeline.git
composer config repositories.stream-preprocess-unfinal vcs https://github.com/stream-preprocess/unfinal.git
composer require stream-preprocess/pipeline:dev-master stream-preprocess/unfinal:dev-master
```

After publication, install a released version with:

```sh
composer require stream-preprocess/unfinal
```

## Usage

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Unfinal\UnfinalTransformer;

Pipe::transform(new UnfinalTransformer(), Priority::Final, Pattern::ext('php'));
```

Without a shared AST, the transformer uses PHP's tokenizer and replaces each `final` modifier with spaces, preserving line positions. Strings, comments and names such as `Example::final()` remain unchanged. If `stream-preprocess/php-parser-bridge` has attached a shared AST, the transformer updates its nodes and marks the document dirty for the bridge middleware to print. The parser bridge is optional and is not a runtime dependency.

## Documentation

- [Architecture](https://github.com/stream-preprocess/stream-preprocess/blob/master/docs/architecture.md) — package relationships and the direction of the ecosystem.

## Development

See the monorepo's [contributing guide](https://github.com/stream-preprocess/stream-preprocess/blob/master/CONTRIBUTING.md) for setup and development instructions.

## Acknowledgments

Many thanks to David Grudl and the contributors of [dg/bypass-finals](https://github.com/dg/bypass-finals) for pioneering on-the-fly `final` removal in PHP using a `file://` stream wrapper. This package adapts that concept to `stream-preprocess/pipeline` so multiple stream preprocessors can coexist without competing for the single `file://` wrapper.

## License

Licensed under the [MIT License](LICENSE).
