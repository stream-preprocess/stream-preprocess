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

Run package-specific checks from the directory of the package you are working on:

- `packages/core/pipeline`
- `packages/integrations/php-parser-bridge`
- `packages/applications/unfinal`

Alternatively, run `composer setup` from any of these directories to install the shared dependencies and tools at the repository root.

## Checks

Run all package test suites together from the repository root:

```sh
vendor/bin/phpunit
```

Run the tests, static analysis, and style checks from the package directory:

```sh
composer check
```

This also runs the integration smoke test for php-parser-bridge and unfinal. To run checks individually:

```sh
composer test
composer phpstan
composer ecs
composer smoke # php-parser-bridge and unfinal
```

To run mutation testing with a coverage driver enabled:

```sh
composer infection
```

Pass additional arguments after `--`, for example `composer infection -- --threads=1`.

The unfinal Infection configuration fails if any mutation times out.

To check that the root `require` contains the same constraint for every external package requirement, run from the repository root:

```sh
php tools/check-composer-dependencies.php
```

The check compares constraint strings exactly and excludes dependencies on the packages in this repository.

## Package repositories

The subtree split workflow publishes the history of each package on pushes to the monorepo's `master` branch. It can also be run manually from `master`.

| Monorepo path | Destination |
| --- | --- |
| `packages/core/pipeline` | `stream-preprocess/pipeline` |
| `packages/integrations/php-parser-bridge` | `stream-preprocess/php-parser-bridge` |
| `packages/applications/unfinal` | `stream-preprocess/unfinal` |

Each split is pushed to the destination's `master` branch without force. Keep the destination branches writable by the split app and avoid independent commits on them. The workflow does not create repositories or publish tags or releases.

To enable the workflow, create the destination repositories and install a GitHub App on them with **Contents: read and write** and **Workflows: read and write** repository permissions. The workflow permission is needed for pipeline's historical workflow files. Configure the monorepo's `SUBTREE_SPLIT_APP_CLIENT_ID` Actions variable and `SUBTREE_SPLIT_APP_PRIVATE_KEY` Actions secret with the app's client ID and private key. Once configured, run the workflow on `master` to perform the initial split.
