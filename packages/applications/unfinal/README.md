# stream-preprocess/unfinal

A pipeline transformer that removes `final` modifiers from PHP classes, methods and constants while preserving other source text.

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Unfinal\UnfinalTransformer;

Pipe::transform(new UnfinalTransformer(), Priority::Final, Pattern::ext('php'));
```

Without a shared AST, the transformer uses PHP's tokenizer and replaces each `final` modifier with spaces, preserving line positions. Strings, comments and names such as `Example::final()` remain unchanged. If `stream-preprocess/php-parser-bridge` has attached a shared AST, the transformer updates its nodes and marks the document dirty for the bridge middleware to print. The parser bridge is optional and is not a runtime dependency.

## Development

See the monorepo's [contributing guide](https://github.com/stream-preprocess/stream-preprocess/blob/master/CONTRIBUTING.md) for setup and development instructions.
