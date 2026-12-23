<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/../infection-adapter/tests/fixtures/subject/bootstrap.php';

if (getenv('MUTATION_PROTOTYPE_ACTIVE') === '1') {
    \StreamPreprocess\MutationPrototype\PlusMutation::register(
        (string) realpath(__DIR__ . '/../infection-adapter/tests/fixtures/subject/src/Calculator.php'),
        (string) getenv('MUTATION_PROTOTYPE_RECEIPT'),
    );
}
