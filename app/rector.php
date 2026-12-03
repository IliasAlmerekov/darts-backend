<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Attribute\SortAttributeNamedArgsRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\EntityDocumentCreateMockToDirectNewRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsOrAssertSameFloatParameterToSpecificMethodsTypeRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\WithCallbackIdenticalToStandaloneAssertsRector;

// `composer fix` applies these rules; `composer rector` runs them with --dry-run, so a
// finding fails `composer qa`, scripts/verify.sh and CI. The codingStyle set stays off
// because PHP-CS-Fixer owns formatting.
return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests'])
    ->withCache(__DIR__.'/var/rector')
    ->withImportNames(removeUnusedImports: true)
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
        // A controller action can take an argument only for its binding, such as a
        // #[MapRequestPayload] DTO that triggers validation, and never read it.
        RemoveUnusedPublicMethodParameterRector::class,
        // Reordering named arguments changes nothing at runtime, and the OpenAPI attributes
        // read better with summary before description.
        SortAttributeNamedArgsRector::class,
        SortCallLikeNamedArgsRector::class,
        // The tests call PHPUnit's static assertions as self::assert*().
        PreferPHPUnitThisCallRector::class,
        // assertSame() on a float compares exactly; the statistics are deterministic, so a
        // delta would only weaken the tests.
        AssertEqualsOrAssertSameFloatParameterToSpecificMethodsTypeRector::class,
        // Replaces a mocked entity with `new Entity()` but drops the stubbed return values,
        // so `->method('isDoubleOut')->willReturn(true)` becomes a bare `isDoubleOut()` call.
        EntityDocumentCreateMockToDirectNewRector::class,
        // Casts mixed array values to string, which phpstan-strict-rules reports as cast.string.
        StringCastAssertStringContainsStringRector::class,
        // Turns a bool callback into one that returns void, which PHPUnit's callback() rejects.
        WithCallbackIdenticalToStandaloneAssertsRector::class,
    ]);
