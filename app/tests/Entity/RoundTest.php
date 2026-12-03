<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Round;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RoundTest extends TestCase
{
    public function testSetStartedAtNullClearsTheStart(): void
    {
        $round = new Round()->setStartedAt(new DateTimeImmutable('2026-12-03 10:00:00'));

        $round->setStartedAt(null);

        self::assertNull($round->getStartedAt());
    }

    public function testSetStartedAtKeepsAnImmutableStart(): void
    {
        $startedAt = new DateTimeImmutable('2026-12-03 10:00:00');

        self::assertSame($startedAt, new Round()->setStartedAt($startedAt)->getStartedAt());
    }

    public function testSetStartedAtStoresAMutableStartAsImmutable(): void
    {
        $startedAt = new DateTime('2026-12-03 10:00:00');

        $stored = new Round()->setStartedAt($startedAt)->getStartedAt();

        self::assertInstanceOf(DateTimeImmutable::class, $stored);
        self::assertSame('2026-12-03 10:00:00', $stored->format('Y-m-d H:i:s'));
    }
}
