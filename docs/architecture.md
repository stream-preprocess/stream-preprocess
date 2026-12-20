# Stream Preprocess Architecture

Stream Preprocess is a collection of packages for composing file preprocessing in PHP. Tools such as AOP frameworks, mutation testing tools, and final-modifier removers have historically needed their own file interception mechanisms. The goal is to give such tools a common pipeline API so that their processing can be combined in a single file access flow.

This document describes the relationship between packages in the monorepo and the direction of the ecosystem. Package-specific behavior and APIs are documented with each package.

## Package layout

| Directory | Role | Current package |
| --- | --- | --- |
| `packages/core/` | Core contracts and pipeline implementation | [pipeline](../packages/core/pipeline/) |
| `packages/integrations/` | Bridges to external libraries or technologies | [php-parser-bridge](../packages/integrations/php-parser-bridge/) |
| `packages/applications/` | Packages applying the pipeline to specific tasks | [unfinal](../packages/applications/unfinal/), [power-assert](../packages/applications/power-assert/) |

Here, “application” means an application of the pipeline to a particular problem; it does not imply a standalone executable. The directories organize the monorepo and are not part of the distributed package names or namespaces.

Each package has its own Composer metadata and is split into a separate distribution repository. The root Composer project provides a shared development environment and autoload configuration; it declares the child packages as replaced, rather than depending on their directories through Composer path repositories. See [CONTRIBUTING.md](../CONTRIBUTING.md) for development and CI details.

## Current packages

```text
php-parser-bridge ──requires──> pipeline
        ▲  │                       ▲
        │  └──requires──> nikic/php-parser
        │                          │
power-assert ────────requires──────┤
                                   │
unfinal ─────────────requires──────┘
   └──optionally uses a shared AST from php-parser-bridge
```

- **[pipeline](../packages/core/pipeline/)** provides the preprocessing pipeline (`Pipe` and standalone `Pipeline`), stream wrapper, `Runner\BuildRunner`, `Runner\AutoloaderRunner`, matching, and request and response types. It requires PHP but has no external package dependencies. Its [design](../packages/core/pipeline/docs/DESIGN.md) and [API reference](../packages/core/pipeline/docs/api.md) describe its behavior.
- **[php-parser-bridge](../packages/integrations/php-parser-bridge/)** connects the pipeline to `nikic/php-parser`. It provides a lazily parsed shared AST (`AstDocument`), `AstBridge` registration helper, and single-pass format-preserving rendering. See its [shared AST contract](../packages/integrations/php-parser-bridge/docs/contract.md).
- **[unfinal](../packages/applications/unfinal/)** removes `final` modifiers. It requires the pipeline and PHP's tokenizer extension. When a bridge document is present, it modifies the shared AST; otherwise it uses the tokenizer. The bridge is optional and is not a Composer dependency of unfinal.
- **[power-assert](../packages/applications/power-assert/)** expands `$this->assert($expr, $message)` calls through the shared AST into inline sub-expression captures and renders `power-assert-js`-style failure diagrams for PHPUnit (`PowerAssertTrait`, `PowerAssertExtension`, `PowerAssertTransformer`).

The shared AST is an integration convention between participating packages, not a requirement of the pipeline itself. This keeps parser dependencies out of processors that only need streams or tokens. See the package READMEs for registration and usage.

## Composition

Handlers can be registered globally on `Pipe` (which installs the `file://` stream wrapper) or on a standalone `Pipeline` instance with local extension exclusions. A standalone `Pipeline` can run through:

- **Stream wrapper (`Pipe::attach()`)**: intercepts read-only `file://` opens, including `include`, `require`, and non-PHP files.
- **Autoloader (`Runner\AutoloaderRunner`)**: intercepts class/interface/trait/enum autoloading using a file resolver such as Composer's `ClassLoader::findFile(...)`, writing transformed classes to a cache directory while requiring unmatched classes directly.
- **Ahead-of-time build (`Runner\BuildRunner`)**: transforms files or directory trees into an output directory ahead of time, copying or skipping unmatched files.

Across all modes, path patterns select handlers and transform priorities provide a shared ordering vocabulary: `Macro`, `Normal`, `Instrument`, and `Final`. The phases allow processors to be ordered by their role rather than by knowledge of specific packages. For example, unfinal can run in `Final` after earlier source transformations. Coverage and runtime semantics (such as `__FILE__` / `__DIR__` and non-class `include` handling) differ by execution mode; see the [pipeline API reference](../packages/core/pipeline/docs/api.md) for details.

A PHP transformation may use the parser bridge to share one lazily parsed AST with other consumers and print it after changes. A transformation that does not need an AST can instead operate on the response stream. Actual behavior depends on the processors registered by the application; the pipeline does not automatically integrate third-party tools.

## Directions under consideration

The following ideas are design directions, not implemented features or guarantees:

- **Higher-level runner tooling:** `pipeline` now separates standalone `Pipeline` definitions from `Pipe::attach()`, `Runner\BuildRunner`, and `Runner\AutoloaderRunner`, but CLI entry points, incremental build/cache invalidation strategies, and framework-specific autoloader integrations remain to be designed.
- **Environment-specific profiles:** Standalone `Pipeline` instances can be constructed separately for development, tests, and production builds (for example, omitting test-only hooks from a production build). Higher-level configuration and lifecycle conventions remain open.
- **Additional applications:** Explore AOP weaving, test seams, clock mocking, and an in-memory or virtual filesystem. Names, boundaries, dependencies, and compatibility with the pipeline are undecided. Existing tools such as Go! AOP, Infection, and typephp are examples of possible use cases, not existing integrations.

These directions may require changes to the current contracts before they reach `1.0`. The shared AST contract is documented in [php-parser-bridge/docs/contract.md](../packages/integrations/php-parser-bridge/docs/contract.md).
