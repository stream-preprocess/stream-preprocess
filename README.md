# Stream Preprocess

A collection of composable PHP stream preprocessing packages.

| Package | Description |
| --- | --- |
| [pipeline](packages/core/pipeline/) | Core file access and preprocessing pipeline. |
| [php-parser-bridge](packages/integrations/php-parser-bridge/) | Shared PHP AST integration for the pipeline. |
| [unfinal](packages/applications/unfinal/) | Transformer that removes PHP `final` modifiers. |
| [power-assert](packages/applications/power-assert/) | Power Assert macro and PHPUnit extension using the shared AST. |

Each package has its own Composer metadata and documentation. Development tools are shared at the monorepo root.

`applications` contains packages that apply the pipeline to specific tasks; it does not imply that they are standalone executables.

See [Architecture](docs/architecture.md) for package relationships and the direction of the ecosystem.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for setup and development instructions.
