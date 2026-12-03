<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use Override;
use ReflectionProperty;
use ShipMonk\PHPStan\DeadCode\Provider\ReflectionBasedMemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;

/**
 * Tells shipmonk/dead-code-detector that the Symfony Serializer reads the public properties
 * of a class or property tagged `@serialized`: ApiViewSubscriber writes those DTOs into the
 * JSON body, so no PHP code reads them. Untagged DTOs stay checked.
 */
final class SerializedDtoUsageProvider extends ReflectionBasedMemberUsageProvider
{
    private const string TAG = '@serialized';

    #[Override]
    protected function shouldMarkPropertyAsRead(ReflectionProperty $property): ?VirtualUsageData
    {
        if (!$property->isPublic()) {
            return null;
        }

        $classDoc = $property->getDeclaringClass()->getDocComment();
        $propertyDoc = $property->getDocComment();
        if (!$this->isTagged($classDoc) && !$this->isTagged($propertyDoc)) {
            return null;
        }

        return VirtualUsageData::withNote('Read by the Symfony Serializer');
    }

    private function isTagged(string|false $docComment): bool
    {
        return false !== $docComment && 1 === preg_match('/(?:\/\*\*|\*|\s)'.preg_quote(self::TAG, '/').'\b/', $docComment);
    }
}
