<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/config',
    ])
    ->withSkip([
        __DIR__ . '/tests/TestApplication',
        // Older symfony/http-client versions put an invalid header, here with the OAuth token, in the exception message.
        ThrowWithPreviousExceptionRector::class => [__DIR__ . '/src/Api/TpayClient.php'],
    ])
    // PHP 8.2 is the lowest supported version, so no newer syntax is introduced.
    ->withPhpSets(php82: true)
    ->withComposerBased(phpunit: true, symfony: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        earlyReturn: true,
    )
    ->withImportNames(importShortClasses: true, removeUnusedImports: true);
