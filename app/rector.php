<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;

// `composer fix` applies these rules; `composer rector` runs them with --dry-run, so a
// finding fails `composer qa`, scripts/verify.sh and CI. The codingStyle set stays off
// because PHP-CS-Fixer owns formatting.
return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests'])
    ->withCache(__DIR__.'/var/rector')
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withSkip([
        // The fixtures are unread on purpose: the test checks which of them count as read.
        RemoveUnusedPrivatePropertyRector::class => [__DIR__.'/tests/PHPStan/SerializedDtoUsageProviderTest.php'],
    ]);
