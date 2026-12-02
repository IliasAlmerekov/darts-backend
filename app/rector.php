<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;

// Reports dead code that PHPStan and shipmonk/dead-code-detector miss. `composer dead-code`
// runs it with --dry-run, so a finding fails the build.
return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests'])
    ->withCache(__DIR__.'/var/rector')
    ->withRules([
        RemoveUnusedVariableAssignRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveUnusedPrivatePropertyRector::class,
        RemoveUnusedPromotedPropertyRector::class,
    ])
    ->withSkip([
        // The fixtures are unread on purpose: the test checks which of them count as read.
        RemoveUnusedPrivatePropertyRector::class => [__DIR__.'/tests/PHPStan/SerializedDtoUsageProviderTest.php'],
    ]);
