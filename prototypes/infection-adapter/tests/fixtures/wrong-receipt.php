<?php

declare(strict_types=1);
return static function (string $original, string $mutant, string $receipt): void {
    file_put_contents($receipt, 'not-applied');
};
