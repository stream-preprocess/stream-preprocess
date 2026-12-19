# Contributing

## Development environment

Use PHP 8.3 or later and Composer. CI tests PHP 8.3 through 8.6 with both the highest and lowest supported dependencies; the other checks use PHP 8.6. Infection also requires a code coverage driver such as PCOV or Xdebug.

Each package has its own Composer dependencies and development tools. Run the commands below from the directory of the package you are working on:

- `packages/core/pipeline`
- `packages/integrations/php-parser-bridge`
- `packages/applications/unfinal`

Install the package dependencies and the tools managed by Composer bin plugin:

```sh
composer install
composer bin all install
```

The integration and application packages currently resolve their dependencies on other packages through Composer path repositories in this monorepo. The php-parser-bridge integration requires the local pipeline package; unfinal requires the local pipeline and, for development, the local php-parser-bridge integration. Keep those directories available when installing dependencies.

## Checks

Run the tests, static analysis, and style checks from the package directory:

```sh
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/ecs check
```

The php-parser-bridge and unfinal packages also have an integration smoke test:

```sh
php tests/smoke.php
```

To run mutation testing with a coverage driver enabled:

```sh
vendor/bin/infection --threads=max
```

The unfinal Infection configuration fails if any mutation times out.

## Package repositories

The subtree split workflow publishes the history of each package on pushes to the monorepo's `master` branch. It can also be run manually from `master`.

| Monorepo path | Destination |
| --- | --- |
| `packages/core/pipeline` | `stream-preprocess/pipeline` |
| `packages/integrations/php-parser-bridge` | `stream-preprocess/php-parser-bridge` |
| `packages/applications/unfinal` | `stream-preprocess/unfinal` |

Each split is pushed to the destination's `master` branch without force. Keep the destination branches writable by the split app and avoid independent commits on them. The workflow does not create repositories or publish tags or releases.

To enable the workflow, create the destination repositories and install a GitHub App on them with **Contents: read and write** and **Workflows: read and write** repository permissions. The workflow permission is needed for pipeline's historical workflow files. Configure the monorepo's `SUBTREE_SPLIT_APP_CLIENT_ID` Actions variable and `SUBTREE_SPLIT_APP_PRIVATE_KEY` Actions secret with the app's client ID and private key. Once configured, run the workflow on `master` to perform the initial split.
