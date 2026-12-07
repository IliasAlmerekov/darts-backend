<?php

declare(strict_types=1);

namespace App\Tests\Service\Game;

use App\Service\Game\StateVersionCondition;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * If-Match compares strongly, If-None-Match weakly, both over a comma-separated list of tags.
 */
final class StateVersionConditionTest extends TestCase
{
    private const string VERSION = 'c9a4f0d9';

    public function testAbsentOrBlankHeaderIsNoCondition(): void
    {
        self::assertNull(StateVersionCondition::fromHeader(null));
        self::assertNull(StateVersionCondition::fromHeader(" \t"));
    }

    /**
     * @return Iterator<string, array{string, bool, bool}>
     */
    public static function headers(): Iterator
    {
        yield 'quoted version' => ['"c9a4f0d9"', true, true];
        yield 'other version' => ['"stale"', false, false];
        yield 'star' => ['*', true, true];
        yield 'star after another tag' => ['"stale", *', true, true];
        yield 'version after another tag' => ['"stale", "c9a4f0d9"', true, true];
        yield 'weak version' => ['W/"c9a4f0d9"', false, true];
        yield 'weak version after another tag' => ['"stale", W/"c9a4f0d9"', false, true];
        yield 'version after a weak tag' => ['W/"stale", "c9a4f0d9"', true, true];
    }

    #[DataProvider('headers')]
    public function testMatchesTheCurrentVersion(string $header, bool $strong, bool $weak): void
    {
        $condition = StateVersionCondition::fromHeader($header);
        self::assertInstanceOf(StateVersionCondition::class, $condition);

        self::assertSame($strong, $condition->matchesStrongly(self::VERSION), 'strong');
        self::assertSame($weak, $condition->matchesWeakly(self::VERSION), 'weak');
    }
}
