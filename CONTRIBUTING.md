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
- `packages/applications/power-assert`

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

## AI-Assisted Contributions

Using AI-assisted development tools and coding agents (such as Claude, ChatGPT, GitHub Copilot, and similar tools) is permitted when contributing to this project.

However, contributors must understand the code they submit and take full responsibility for it, regardless of whether it was written manually or generated with AI assistance.

All contributions must meet the project's existing standards for code quality, correctness, maintainability, testing, and documentation.

**Pull requests containing commits that list AI tools as co-authors (for example, via `Co-authored-by:` trailers) cannot be merged.** AI tools must not be listed as co-authors in Git commit messages or pull request attribution. The human contributor submitting the changes must take responsibility for the contribution and its implementation.

Maintainers reserve the right to request clarification, additional tests, or revisions when a contributor cannot adequately explain or justify their implementation.

## Package repositories

The subtree split workflow publishes the history of each package on pushes to the monorepo's `master` branch. It can also be run manually from `master`.

| Monorepo path | Destination |
| --- | --- |
| `packages/core/pipeline` | `stream-preprocess/pipeline` |
| `packages/integrations/php-parser-bridge` | `stream-preprocess/php-parser-bridge` |
| `packages/applications/unfinal` | `stream-preprocess/unfinal` |
| `packages/applications/power-assert` | `stream-preprocess/power-assert` |

Each split is pushed to the destination's `master` branch without force. Keep the destination branches writable by the split app and avoid independent commits on them. The workflow does not create repositories or publish tags or releases.

To enable the workflow, create the destination repositories and install a GitHub App on them with **Contents: read and write** and **Workflows: read and write** repository permissions. The workflow permission is needed for pipeline's historical workflow files. Configure the monorepo's `SUBTREE_SPLIT_APP_CLIENT_ID` Actions variable and `SUBTREE_SPLIT_APP_PRIVATE_KEY` Actions secret with the app's client ID and private key. Once configured, run the workflow on `master` to perform the initial split.

## Versioning policy

The next release of each package is planned as `0.1.0`. Within the `0.1.x` series, patch releases maintain backward compatibility with the public API. Changes that break compatibility require a new minor version while the major version is `0`.

The released bridge and unfinal `0.0.1` packages depend on pipeline `^0.0.1`, which does not include `0.0.2` or `0.1.0`. When preparing their `0.1.0` releases, first release pipeline `0.1.0`, update their pipeline constraint to `^0.1.0`, and verify both packages against the released pipeline. Composer users who already require `^0.0.1` must update their own constraints to receive `0.1.0`; previously published package metadata cannot be changed by editing this repository.

## Releasing packages

The split workflow publishes package branches but does not create tags or GitHub releases. Release each package from its own distribution repository; its split history has different commit IDs from the monorepo.

1. Select the package and version, review its changes, metadata, public API, supported PHP versions, known limitations, and release notes. Check dependency constraints and release required dependency versions first. In particular, release pipeline before bridge or unfinal when they require a new pipeline version; verify both standalone behavior and integration with the released dependencies.
2. Push the intended monorepo commit to `master`. Confirm that its test and actions lockfile workflows pass and that Subtree Split completes successfully. The test workflow skips documentation-only changes; in that case, confirm that the latest tested code is unchanged and run appropriate local checks.
3. From an up-to-date monorepo checkout at the intended commit, calculate the split commit and compare it with the distribution repository's `master`. For example, to prepare pipeline `0.1.0`:

   ```sh
   PACKAGE_PATH=packages/core/pipeline
   PACKAGE_NAME=pipeline
   RELEASE_VERSION=0.1.0
   MONOREPO_COMMIT=$(git rev-parse HEAD)
   SPLIT_COMMIT=$(git subtree split --prefix="$PACKAGE_PATH" "$MONOREPO_COMMIT")
   git ls-remote "https://github.com/stream-preprocess/$PACKAGE_NAME.git" refs/heads/master
   printf 'Expected split commit: %s\n' "$SPLIT_COMMIT"
   ```

   Use the package paths and destination names in the table above for bridge or unfinal. The remote commit must match `SPLIT_COMMIT`. The workflow checks out `master` when it runs, so a newer push may cause it to publish a different commit. If they differ, resolve which commit to release and verify its checks and split before continuing.

   Inspect the split package and archive, including `LICENSE` and the files needed by users. For example, `git archive "$SPLIT_COMMIT" | tar -tf -` lists the files after `.gitattributes` exclusions.
4. In a separate clone of the distribution repository, confirm that the verified split commit is available and the intended tag does not already exist. Create an annotated tag on that exact commit and push it. With the variables above still set:

   ```sh
   RELEASE_DIR=$(mktemp -d)
   git clone "https://github.com/stream-preprocess/$PACKAGE_NAME.git" "$RELEASE_DIR/$PACKAGE_NAME"
   cd "$RELEASE_DIR/$PACKAGE_NAME"
   git tag -a "v$RELEASE_VERSION" "$SPLIT_COMMIT" -m "Release v$RELEASE_VERSION"
   git push origin "refs/tags/v$RELEASE_VERSION"
   ```

   Publish a GitHub release with the reviewed notes in the distribution repository. Never move an already published tag; use a new version for a correction.
5. Confirm that Packagist indexes the tag and its source reference matches the verified split commit. If automatic updates have not run, check the distribution repository's Packagist integration or request an update there. In a clean project without a custom VCS repository, install the released version:

   ```sh
   composer require "stream-preprocess/$PACKAGE_NAME:$RELEASE_VERSION"
   ```

   Run the package's README example or equivalent smoke test. For bridge, also verify its integration with pipeline; for unfinal, verify both tokenizer-only behavior and integration with the released parser bridge. Check resolved versions and repeat for any other supported dependency combinations relevant to the release.
