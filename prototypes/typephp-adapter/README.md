# TypePHP Adapter PoC (Proposed Public API)

Proof-of-concept middleware adapter connecting the forked [`zonuexe/typephp`](https://github.com/zonuexe/typephp/tree/feat/pipeline-integration-api) branch to `stream-preprocess/pipeline` using **only public `TypePHP\TypePHP` APIs** (zero `TypePHP\Internal\*` imports in `src/`).

> This is a PoC kept under `prototypes/` so it does not affect root `composer.json` or `tools/check-composer-dependencies.php`.

## Running Tests

```sh
cd prototypes/typephp-adapter
composer install
vendor/bin/phpunit
```

Requires PHP 8.3+ and Composer. Installs `typephp/typephp` (`dev-feat/pipeline-integration-api`) from [`https://github.com/zonuexe/typephp.git`](https://github.com/zonuexe/typephp/tree/feat/pipeline-integration-api) and symlinks the sibling packages from this monorepo.

`composer.json` sets:

```json
"extra": {
    "typephp": {
        "auto-boot": false
    }
}
```

Do **not** use `TYPEPHP_DISABLE=true` here because it also sets `RuntimeTypeChecker::$isEnabled = false`.

## Architecture

- [`TypePhpMiddleware`](src/TypePhpMiddleware.php) implements `MiddlewareInterface` so it receives `$request->path` and `$request->options` (needed for `STREAM_OPEN_FOR_INCLUDE`, `FileFilter`, `SpecialTypeResolver`, `IgnoreManager`, and telemetry).
- [`TypePhpBridge`](src/TypePhpBridge.php) mirrors `AstBridge`:
  - `register(Pipeline $pipeline, ...)` defaults to `includeOnly: false` (for `BuildRunner` / `AutoloaderRunner`).
  - `registerGlobal(...)` defaults to `includeOnly: true` (for `Pipe`).
  - Calls `ViolationCollector::registerShutdownHandler()` when `on_violation` is `'report'`.
- Default priority is `Priority::Normal` (`0`), sitting **outside** `AstBridge`'s `AstMiddleware` (`1000`):
  - Shared AST transforms (e.g. `power-assert` at `Priority::Instrument`) run inside `AstMiddleware` and flush their changes first.
  - `TypePhpMiddleware` then runs `StreamWrapper::transformSource($source, $resolvedPath)` on the flushed source so `TypePHPPrinter` preserves line numbers and custom attributes (`typephp_needs_parens`, `typephp_injected`, `typephp_inline`, `typephp_multiline_call`, `typephp_multiline_array`).
  - If an `AstDocument` attribute is still present after replacement, it is invalidated (`null`) per the shared AST contract.
  - For `unfinal` composition, running `UnfinalTransformer` as raw-stream middleware **outside** `TypePhpMiddleware` (e.g. priority `-50`) lets `typephp` keep seeing `final` modifiers while still stripping `final` from the output.

## Verified Cases (`tests/TypePhpAdapterTest.php`)

- `Pipe` standalone runtime enforcement (`TypePHP\Exception\TypeError`) without registering `TypePHP\Internal\Io\StreamWrapper`
- `includeOnly: true` bypassing `file_get_contents()`
- Guard throwing `LogicException` when `TypePHP\Internal\Io\StreamWrapper` is already registered
- Coexistence with `AstBridge` + `PowerAssertTransformer` on the same file
- Coexistence with `UnfinalTransformer` (raw-stream middleware outside `TypePhpMiddleware`)
- Exact line count preservation and `??=` (`typephp_needs_parens`) output validity
- `BuildRunner` AOT transformation without any stream wrapper
- `AutoloaderRunner` autoload-only transformation without any stream wrapper
- Cross-file `@phpstan-import-type` metadata resolution without recursion
- `report` mode (`ViolationCollector`) without throwing
- `AstDocument` attribute invalidation after replacing the stream
- Skipping excluded `.blade.php` and `@typephp-ignore-file` files

## Findings for an Upstream Proposal to `typephp`

1. **Public source-transform API (`@internal` decoupling)**
   - Currently `StreamWrapper`, `FileFilter`, `PathMatcher`, `Config`, `ViolationCollector`, `ContractVisitor`, and `TypePHPPrinter` are all `@internal`.
   - A small public API such as `TypePHP::transformSource(string $source, string $filePath): string`, `TypePHP::shouldTransformPath(string $path): bool`, and `TypePHP::bootRuntimeOnly(): void` (shutdown handler without registering `file://`) would remove all `@internal` coupling.
2. **Wrapper registration conflict**
   - `src/bootstrap.php` registers `file://` automatically whenever `auto_boot` is enabled.
   - If another `file://` wrapper overwrites `StreamWrapper`, calling `StreamWrapper::unregister()` and `Pipe::reset()` out of order emits `stream_wrapper_restore(): file:// was never changed, nothing to restore`.
   - An explicit mode / option for delegating interception to an external pipeline avoids competing for `file://`.
3. **Cache key & composition**
   - `typephp`'s `CacheManager` keys only on on-disk path + mtime + `typephp` config. When upstream preprocessors (e.g. `power-assert`) mutate the source first, `CacheManager` cannot distinguish upstream-transformed output from raw disk content.
   - Allowing the caller to pass an upstream fingerprint/salt (or keeping caching in the pipeline's outer middleware) makes caching safe across composed pipelines.
4. **Shared AST feasibility**
   - `TypePHPPrinter` relies on custom node attributes (`typephp_needs_parens`, `typephp_injected`, `typephp_inline`, `typephp_multiline_call`, `typephp_multiline_array`).
   - `AstDocument::render()` uses `PhpParser\PrettyPrinter\Standard`, which ignores those attributes. Sharing an AST requires either:
     - allowing `php-parser-bridge` to swap/decorate the printer, or
     - expressing `typephp_needs_parens` with standard AST nodes so output remains semantically valid under `Standard`.
5. **Performance considerations for the production version**
   - This prototype disables caching (`cache: false`) and reads/rewrites through `php://temp` in memory on every include.
   - For parity with native `typephp`, the production integration should:
     - fast-path vendor/non-include/non-`.php`/bypassed paths without calling `realpath()` or opening streams repeatedly (mirroring `StreamWrapper::$bypassedPathCache` / `$realpathCache` / `PathMatcher::mayPathBeIncluded()`),
     - cache transformed output on disk keyed by `(path, mtime, typephp fingerprint, upstream pipeline fingerprint)` so OPcache/disk reads bypass parsing entirely on cache hits, and
     - avoid extra `stream_get_contents()` + `php://temp` copies on cache misses or unchanged files (e.g. serving the cached file handle directly).
