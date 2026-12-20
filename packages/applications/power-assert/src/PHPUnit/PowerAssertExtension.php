<?php

declare(strict_types=1);

namespace StreamPreprocess\PowerAssert\PHPUnit;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use StreamPreprocess\PhpParserBridge\AstBridge;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\PowerAssert\PowerAssertTransformer;

/**
 * PHPUnit extension that registers {@see AstBridge} and {@see PowerAssertTransformer}
 * on the global `file://` preprocessing pipeline.
 *
 * Optional parameter `suffix` restricts transformation to files ending with that suffix;
 * by default, `Pattern::suffix('Test.php')` is used to avoid eagerly parsing vendor files.
 */
final readonly class PowerAssertExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $suffix = $parameters->has('suffix') ? $parameters->get('suffix') : 'Test.php';
        $pattern = Pattern::suffix($suffix);

        AstBridge::registerGlobal($pattern);
        Pipe::transform(new PowerAssertTransformer(), Priority::Instrument, $pattern);
    }
}
