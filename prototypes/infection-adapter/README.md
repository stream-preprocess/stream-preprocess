# Experimental Infection upstream hook

This proof of concept installs the experimental `infection/infection` fork from
GitHub using a Composer VCS repository and the `experiment/mutant-loader-hook`
branch. It does not replace `infection/include-interceptor`.

Run `composer install`, then `composer check` with PCOV or Xdebug enabled.
The smoke test runs a real Infection process with two workers. It checks mutant-specific failures, the
unmodified default interceptor, lifecycle changes before and after application,
shutdown changes, and absent or invalid receipts.

Infection selects the experimental PHPUnit-only hook through
`INFECTION_MUTANT_ADAPTER_BOOTSTRAP`. The generated PHPUnit bootstrap loads that
file and invokes its returned callable with the original path, mutant path and a
unique receipt path owned by the parent. The child adapter installs the pipeline
interceptor and writes `applied` only after the mutant was opened and the pipeline
generation remained unchanged until its deferred shutdown check. The parent
checks the receipt before accepting the mutant result; failure aborts Infection
with a nonzero exit code. Temporary receipts are deleted by the parent.

This is a protocol experiment, not a stable or tamper-proof API. A receipt is an
adapter assertion, not independent proof of executed PHP instructions; another
transformer can still alter the result. Generation changes that occur after the
deferred check, abrupt termination and cached code need further consideration.
The adapter refuses to install if the child has a non-empty `opcache.preload`
setting, even when CLI OPcache is disabled or the preload file is unrelated.
The child writes the `unverified:opcache-preload` receipt and aborts; the parent
reports preload as the reason and rejects the mutation result. The Infection
fork must include support for this receipt value; an older fork reports it as a
generic invalid receipt. If writing the receipt fails, the parent instead reports
the generic unverified result. This avoids accepting an inspected file whose class
was already defined by preload. A missing receipt fails closed, including on
crashes or timeouts; it does not distinguish those causes. The bootstrap environment variable and
PHPUnit-specific implementation are provisional. Broader framework support,
protocol ownership, diagnostics, and upstream acceptance remain open.

To run the fork with the adapter in a project that already registers pipeline
preprocessors, set the bootstrap path when invoking Infection:

```sh
INFECTION_MUTANT_ADAPTER_BOOTSTRAP="$PWD/bootstrap.php" vendor/bin/infection
```

Use the bootstrap in this prototype; adjust the path to its actual location. The
prototype uses the local pipeline and php-parser bridge through Composer path
repositories. Its guard requires the pipeline generation tracking in this repository, so the
published pipeline version alone is insufficient.

## Fixture-specific final AST verification

`composer verify-final` selects `tests/fixtures/plus-verifier-bootstrap.php`.
This experimental verifier supports only the fixture's `Calculator::addOne`
Plus mutant. It checks the mutant's AST before registration and checks the
fixture's final rendered AST after all fixture middleware returns.
The adapter withholds the parent receipt if verification is absent, fails, throws,
or any later observed read fails verification. The fork then aborts with a
nonzero exit code and does not accept a mutation report. The fork reports
missing or unrecognized receipts with the same generic error; it does not yet
report a distinct reason for final AST failure, unsupported mutants, or process
failures.

The existing `bootstrap.php` remains the earlier, unverified experiment; the
final AST verifier is opt-in and is not a general solution. The experimental
internal `FinalStreamObserver` hook runs in `FileStreamWrapper::stream_open()`
after all pipeline middleware and before the stream is returned to PHP. The
fixture also registers an earlier outermost middleware at `PHP_INT_MIN` that
restores the original source; the check detects its replacement. This hook is
also supported experimentally by `BuildRunner` and `AutoloaderRunner` via an
internal per-runner inspector set; it is not a public API. Each runner snapshots
its registered inspectors at the start of an operation and runs them in
registration order. The unread portion of the stream is copied to a temporary
file. Each inspector receives a read-only `FinalStreamContent` value with
`forEachChunk()` and bounded `readAll($maxBytes)` operations; no resource or
temporary path is exposed. The original position is restored for seekable
streams; non-seekable streams are consumed. The inspected snapshot is passed to
the caller through a separate read-only handle. The temporary file remains
available until the caller and any retained content values release it. A held
exception stack trace can also retain a value and extend the file's lifetime.
The first inspection exception stops further inspection; all registered failure
handlers are notified. `Pipe::reset()` and `Pipe::attach()` clear the global
wrapper registry for subsequent reads; per-runner sets are independent.

Chunk inspection uses memory proportional to the chunk size, provided the
consumer does not accumulate the chunks. `readAll()` allocates up to its
explicit limit; this fixture uses a 1 MiB limit because PHP-Parser requires a
complete string. Snapshotting still reads the complete stream before handoff,
uses disk space, and replaces the original stream and its metadata or casting
behavior even when the input is seekable. It may block on streams without EOF.
Temporary-file reopening, concurrent readers, Fiber interleaving, snapshot
lifetime and bounded-memory inspection were verified on GitHub-hosted Windows
with PHP 8.3 and 8.6. Other Windows versions and environments are not covered.
The value object prevents modification through the inspection API; it is not a
security boundary against arbitrary code in the same process.
Validation proves a specific syntactic shape, not that the expression executes
or preserves the mutation's semantics. OPcache caches, external wrappers,
asynchronous changes after handoff and callbacks that run after the deferred
shutdown check remain outside its guarantees.

In the runner experiment, an inspector exception prevents a build write or an
autoload cache write and require. `BuildRunner` inspects unmatched files before
copying them (and preserves their permissions); skipped files are not inspected.
With inspectors enabled, `AutoloaderRunner` also inspects unmatched files and
requires a snapshot through a local wrapper using the original path identity.
Matched files use the cache, which is rewritten after successful inspection.
Neither validation nor the rewrite protects against external filesystem races
or guarantees that PHP executes the inspected code in every configuration.
