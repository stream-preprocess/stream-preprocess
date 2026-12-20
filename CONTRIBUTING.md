# Contributing

## Development environment

Use PHP 8.3 or later and Composer. CI tests PHP 8.3 through 8.6 with both the highest and lowest supported dependencies; the other checks use PHP 8.6. Infection also requires a code coverage driver such as PCOV or Xdebug.

Install the package dependencies and the tools managed by Composer bin plugin from the repository root:

```sh
composer install
composer bin all install
```

The root Composer project autoloads the package sources directly and declares their shared external dependencies. The development tools and their dependencies are shared by all packages.
Each package declares its own autoloading; the root repeats those mappings because Composer uses the root project's autoload configuration when developing the monorepo.
When a package changes its external dependencies, update the root requirements as well: Composer does not resolve the individual package manifests during monorepo setup.

Run package-specific checks from the directory of the package you are working on under `packages/` (see [docs/architecture.md](docs/architecture.md) for the package layout).

Alternatively, run `composer setup` from a package directory to install the shared dependencies and tools at the repository root.

## Development workflow

Run package-specific commands from the directory of the package you are working on under `packages/`:

1. **Create a branch**: Start a feature branch from `master`.
2. **Write strictly typed code with tests**: Begin PHP source files with `declare(strict_types=1);`, and add or update PHPUnit tests covering new behavior and regressions. When changing a package's external dependencies, update the root `composer.json` as well.
3. **Apply EasyCS before committing**: EasyCS (configured per package in `ecs.php`) is the project's authoritative coding standard and formatter. Apply formatting fixes before committing:

   ```sh
   composer ecs -- --fix
   ```

   Use `composer ecs` to verify formatting without modifying files.
4. **Run PHPStan**: All packages must pass PHPStan at `level: max` (with bleeding edge enabled) across both `src/` and `tests/`:

   ```sh
   composer phpstan
   ```

   Use PHPStan to catch type and contract issues early as part of development, not only when CI fails.
5. **Run tests**: Run the package test suite with `composer test`, or all package test suites together from the repository root with `vendor/bin/phpunit`. For packages that define an integration smoke test, also run `composer smoke`.
6. **Run the combined check**: Run tests, PHPStan, EasyCS verification, and any defined smoke test together:

   ```sh
   composer check
   ```

## Mutation testing (Infection)

This project uses Infection for mutation testing to verify the strength of the test suite, not just line coverage. Infection introduces small changes (mutations) into the source code and checks whether PHPUnit detects them by failing.

Its intent is to catch weak assertions, untested branches, and behavioral regressions that ordinary code coverage can miss. With a coverage driver enabled, run it from the package directory:

```sh
composer infection
```

Pass additional arguments after `--`, for example `composer infection -- --threads=1`.

Some packages configure stricter Infection rules (such as `maxTimeouts: 0`); see each package's `infection.json.dist`.

## Other checks and CI

To check that the root `require` contains the same constraint for every external package requirement, run from the repository root:

```sh
php tools/check-composer-dependencies.php
```

The check compares constraint strings exactly and excludes dependencies on the packages in this repository.

CI also validates the Composer manifests (`composer validate --strict --no-check-publish` for the root and packages, and `composer validate --no-check-publish` for `vendor-bin`) and verifies `.github/workflows/actions.lock` when workflow files change. The `test` workflow skips documentation-only (`**/*.md`) changes.

## AI-Assisted Contributions

Using AI-assisted development tools and coding agents (such as Claude, ChatGPT, GitHub Copilot, and similar tools) is permitted when contributing to this project.

However, contributors must understand the code they submit and take full responsibility for it, regardless of whether it was written manually or generated with AI assistance.

All contributions must meet the project's existing standards for code quality, correctness, maintainability, testing, and documentation.

**Pull requests containing commits that list AI tools as co-authors (for example, via `Co-authored-by:` trailers) cannot be merged.** AI tools must not be listed as co-authors in Git commit messages or pull request attribution. The human contributor submitting the changes must take responsibility for the contribution and its implementation.

Maintainers reserve the right to request clarification, additional tests, or revisions when a contributor cannot adequately explain or justify their implementation.

## Package repositories

This monorepo is the single source of truth for all packages. On pushes to `master`, the [subtree split workflow](.github/workflows/subtree-split.yml) automatically publishes each package to its corresponding read-only distribution repository (`stream-preprocess/<package>`).

Please submit issues and pull requests in this monorepo rather than in the individual distribution repositories.

For subtree split setup and repository details, see [docs/maintainers.md](docs/maintainers.md).

## Versioning policy

While packages are on `0.x`, patch releases maintain backward compatibility with the public API, and breaking changes require a new minor version.

See [docs/maintainers.md](docs/maintainers.md#versioning-policy) for version transition notes and release procedures.
