<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;

final class SerializedDtoUsageProviderTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string, bool}>
     */
    public static function properties(): iterable
    {
        yield 'class tag, multi-line' => [SerializedDtoFixtureTaggedClass::class, 'value', true];
        yield 'property tag, multi-line' => [SerializedDtoFixtureTaggedProperties::class, 'multiLine', true];
        yield 'property tag, single-line' => [SerializedDtoFixtureTaggedProperties::class, 'singleLine', true];
        yield 'property tag after @var, single-line' => [SerializedDtoFixtureTaggedProperties::class, 'afterVar', true];
        yield 'untagged property' => [SerializedDtoFixtureTaggedProperties::class, 'untagged', false];
        yield 'untagged class' => [SerializedDtoFixtureUntaggedClass::class, 'value', false];
        yield 'lookalike tag' => [SerializedDtoFixtureTaggedProperties::class, 'lookalike', false];
        yield 'private property in a tagged class' => [SerializedDtoFixtureTaggedClass::class, 'hidden', false];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('properties')]
    public function testMarksOnlyPublicPropertiesTaggedSerializedAsRead(string $class, string $property, bool $expected): void
    {
        $method = new ReflectionMethod(SerializedDtoUsageProvider::class, 'shouldMarkPropertyAsRead');
        $usage = $method->invoke(new SerializedDtoUsageProvider(), new ReflectionProperty($class, $property));

        self::assertSame($expected, $usage instanceof VirtualUsageData);
    }
}

/**
 * Fixture.
 *
 * @serialized
 */
final class SerializedDtoFixtureTaggedClass
{
    public int $value = 1;

    private int $hidden = 1;
}

final class SerializedDtoFixtureTaggedProperties
{
    /**
     * Fixture.
     *
     * @serialized
     */
    public int $multiLine = 1;

    /** @serialized */
    public int $singleLine = 1;

    /** @var int @serialized */
    public int $afterVar = 1;

    public int $untagged = 1;

    /** @serializedName */
    public int $lookalike = 1;
}

/**
 * Fixture.
 */
final class SerializedDtoFixtureUntaggedClass
{
    public int $value = 1;
}
