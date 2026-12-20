# Shared AST Contract

This document defines the cross-package contract for sharing a lazily parsed `nikic/php-parser` 5 AST across `stream-preprocess/pipeline` middleware and transformers.

## 1. Attribute Key & Optional Consumption

- **Attribute key**: `StreamPreprocess\PhpParserBridge\AstDocument::ATTRIBUTE` (`'stream-preprocess.php-parser-bridge.ast'`).
- **Optional consumers** (packages such as `stream-preprocess/unfinal` that do not require `stream-preprocess/php-parser-bridge` in Composer) should read the attribute by its literal key and narrow it with `$document instanceof AstDocument`:

```php
$document = $response->getAttribute('stream-preprocess.php-parser-bridge.ast');
if ($document instanceof AstDocument) {
    // Share the parsed AST
}
```

If `php-parser-bridge` is not installed or not registered, the check safely evaluates to `false` without triggering autoloading failures.

## 2. Registration & Ordering (`AstBridge`)

`AstTransformer` and `AstMiddleware` work as a pair:

- **`AstTransformer`** attaches a lazy `AstDocument` to `StreamResponse`. It must run **before** all AST consumers, including `Priority::Macro` (`-100`).
- **`AstMiddleware`** flushes a dirty `AstDocument` once after downstream transformers return. It should sit **inside** outer middleware (such as caching or profiling middleware) so outer middleware observes the rendered stream.

Use `AstBridge` to register both with these default priorities (`TRANSFORM_PRIORITY = -1000`, `MIDDLEWARE_PRIORITY = 1000`). Omitting `$pattern` defaults to `new Ext('php')`; passing `pattern: null` explicitly matches all paths (consistent with `Pipeline` and `Pipe`):

```php
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\Pipeline;

$pipeline = AstBridge::register(new Pipeline());
// Or for process-global Pipe:
AstBridge::registerGlobal();
```

Duplicate `AstTransformer` registrations are idempotent: if an `AstDocument` is already attached to `StreamResponse`, `AstTransformer` returns the response unchanged rather than overwriting prior mutations.

## 3. Lazy Parsing, Seekability & Errors

- Attaching `AstDocument` does not read or parse the source stream.
- Parsing occurs lazily on the first call to `nodes()`, `traverse()` (with one or more visitors), or `render()`. Use `isParsed()` to check whether parsing (or `replaceNodes()`) has already occurred.
- The source stream must be seekable; `AstTransformer` restores the stream position after reading.
- Parse errors (`PhpParser\Error`) are not cached and propagate to the caller.

## 4. Mutation & Dirty-State Protocol

Consumers share the same mutable statement nodes in `AstDocument`:

- **In-place node mutation**: When modifying properties/flags of existing nodes obtained via `nodes()` or visited via `traverse()`, the consumer **must** call `$document->markDirty()`.
- **Top-level & structural mutations**:
  - `$document->replaceNodes(array $nodes)` validates and normalizes the top-level `list<Node\Stmt>` and automatically marks the document dirty. If `replaceNodes()` is called before `nodes()`, `render()` prints cleanly with `Standard::prettyPrintFile()`.
  - `$document->traverse(NodeVisitor ...$visitors)` runs `NodeTraverser` over the current statements, updates the top-level statement list, and automatically marks the document dirty whenever any visitor signals a structural mutation (returning a different replacement `Node`, a node array, `NodeVisitor::REMOVE_NODE`, `NodeVisitor::REPLACE_WITH_NULL`, or a modified list from `beforeTraverse`/`afterTraverse`, including inside nested `Namespace_` or `Class_` blocks). Read-only visitors leave `isDirty()` unchanged.
  - Because `traverse()` mutates the shared AST in place, partial in-place mutations are not rolled back if a visitor throws mid-traversal.
- **Flushing**:
  - When `isDirty()` is `true`, `AstMiddleware` renders the AST once using format-preserving printing (or `prettyPrintFile()` if `replaceNodes()` was called without a prior parse), replaces the response stream via `$response->withResource($stream)`, and calls `$document->markClean()`.
  - Calling `markClean()` ensures duplicate `AstMiddleware` registrations will not render the same document twice. (Mutating `AstDocument` inside an outer middleware after `AstMiddleware` has already returned will only be flushed if another `AstMiddleware` wraps that outer middleware.)
  - When `isDirty()` is `false`, `AstMiddleware` returns the original `StreamResponse` untouched, preserving lazy evaluation and the original stream resource.

## 5. Coexistence with Raw-Stream Transformers

Mixing raw-stream transformers (transformers that read `$response->getStream()` and return `$response->withResource($newStream)`) with `AstDocument` requires care:

1. **Before `AstTransformer`**: Raw-stream transformers running at priority `< AstBridge::TRANSFORM_PRIORITY` (`-1000`) modify the stream before `AstDocument` is attached, so `AstDocument` transparently parses the updated stream.
2. **After `AstTransformer`**: If a raw-stream transformer replaces the stream after `AstDocument` is attached, any existing `AstDocument` would either parse the pre-replacement stream (if unparsed) or overwrite the raw replacement on flush (if dirty). Such transformers must invalidate the attribute when replacing the stream:

```php
return $response
    ->withAttribute('stream-preprocess.php-parser-bridge.ast', null)
    ->withResource($newStream);
```

When the attribute is `null`, `AstMiddleware` skips rendering and preserves `$newStream`.
