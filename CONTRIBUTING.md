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

## Releasing pipeline

The split workflow publishes package branches but does not create tags or releases. For the first pipeline release, use the following process. Apply the same approach to other packages after deciding their release versions and dependencies.

1. Review the changes and release notes, including the supported PHP versions, public API, and known limitations. Push the intended monorepo commit to `master` and confirm that its test and actions lockfile workflows pass. For documentation-only changes, the test workflow is skipped; confirm that the latest tested code is unchanged and run appropriate local checks.
2. Confirm that the Subtree Split workflow completes successfully for that commit. The workflow checks out `master` when it runs, so a newer push may cause it to publish a different commit. From an up-to-date monorepo checkout, calculate the expected pipeline commit for the intended monorepo commit and compare it with the distribution repository's `master`:

   ```sh
   git subtree split --prefix=packages/core/pipeline <monorepo-commit>
   git ls-remote https://github.com/stream-preprocess/pipeline.git refs/heads/master
   ```

   The two commit IDs must match before continuing. If they differ, resolve which commit should be released and verify its checks and split first. Inspect the resulting package and its archive, including `LICENSE` and the files needed by users.
3. In a separate clone of `stream-preprocess/pipeline`, confirm that the intended split commit is available, create the version tag on that exact commit, and push the tag. For the first release:

   ```sh
   git clone https://github.com/stream-preprocess/pipeline.git
   cd pipeline
   git tag -a v0.0.1 <verified-split-commit> -m 'Release v0.0.1'
   git push origin refs/tags/v0.0.1
   ```

   Do not tag the monorepo commit as a substitute: the distribution repository has its own split history. Publish release notes on the distribution repository. Do not move an already published tag; use a new version for a correction.
4. Check that [Packagist](https://packagist.org/packages/stream-preprocess/pipeline) has indexed the tag. If automatic updates have not run, check the repository's Packagist integration or request an update there. In a clean project with no custom VCS repository, install the tagged version and run the pipeline README's usage example:

   ```sh
   composer require stream-preprocess/pipeline:0.0.1
   ```

   Confirm the installed version and source reference match the released tag. Before releasing bridge or unfinal, independently check their pipeline version constraints and verify their installation and combined behavior against the released pipeline.
