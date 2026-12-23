<?php

declare(strict_types=1);

use StreamPreprocess\InfectionAdapter\Adapter;

require_once __DIR__ . '/vendor/autoload.php';

return static function (string $original, string $mutant, string $receipt): void {
    Adapter::install($original, $mutant, $receipt);
};
