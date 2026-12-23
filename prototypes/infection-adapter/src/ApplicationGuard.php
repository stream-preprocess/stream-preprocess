<?php

declare(strict_types=1);

namespace StreamPreprocess\InfectionAdapter;

use StreamPreprocess\Pipeline\Internal\FileWrapperState;
use function file_put_contents;
use function fwrite;
use function register_shutdown_function;
use const STDOUT;

/** @internal */
final class ApplicationGuard
{
    private bool $applied = false;

    private bool $finalVerified = false;

    private bool $invalid = false;

    private readonly int $generation;

    public function __construct(private readonly string $receipt, private readonly bool $requireFinalVerification = false)
    {
        $this->generation = FileWrapperState::$generation;
    }

    public function register(): void
    {
        register_shutdown_function(function (): void {
            register_shutdown_function(function (): void {
                if (!$this->applied || $this->invalid || ($this->requireFinalVerification && !$this->finalVerified) || FileWrapperState::$generation !== $this->generation) {
                    fwrite(STDOUT, "Mutant application was not verified.\n");

                    return;
                }
                if (file_put_contents($this->receipt, 'applied') !== 7) {
                    fwrite(STDOUT, "Unable to write mutant application receipt.\n");
                }
            });
        });
    }

    public function recordFinalResult(bool $verified): void
    {
        $this->finalVerified = $this->finalVerified || $verified;
        $this->invalid = $this->invalid || !$verified;
    }

    public function markApplied(): void
    {
        $this->applied = true;
    }
}
