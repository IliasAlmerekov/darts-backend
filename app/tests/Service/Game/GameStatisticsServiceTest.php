<?php

declare(strict_types=1);

namespace App\Tests\Service\Game;

use App\Dto\PlayerStatsDto;
use App\Repository\PlayerStatisticsRepositoryInterface;
use App\Service\Game\GameStatisticsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class GameStatisticsServiceTest extends TestCase
{
    private GameStatisticsService $service;
    private PlayerStatisticsRepositoryInterface&MockObject $playerStatisticsRepository;

    protected function setUp(): void
    {
        $this->playerStatisticsRepository = $this->createMock(PlayerStatisticsRepositoryInterface::class);
        $this->service = new GameStatisticsService($this->playerStatisticsRepository);
    }

    public function testGetPlayerStatsMapsRepositoryRowsToDto(): void
    {
        $this->playerStatisticsRepository
            ->expects(self::once())
            ->method('getPlayerStatistics')
            ->with(10, 0, 'average', 'DESC')
            ->willReturn([
                [
                    'playerId' => 1,
                    'username' => 'alice',
                    'gamesPlayed' => 5,
                    'totalValue' => '150.0',
                    'dartsThrown' => '30',
                    'scoreAverage' => '15.0',
                ],
                [
                    'playerId' => 2,
                    'username' => 'bob',
                    'gamesPlayed' => 3,
                    'totalValue' => '60.0',
                    'dartsThrown' => '0',
                    'scoreAverage' => null, // no darts: the SQL average is NULL
                ],
            ]);

        $result = $this->service->getPlayerStats(10, 0, 'average', 'DESC');

        self::assertCount(2, $result);
        self::assertContainsOnlyInstancesOf(PlayerStatsDto::class, $result);

        /** @var PlayerStatsDto $first */
        $first = $result[0];
        self::assertSame(1, $first->playerId);
        self::assertSame('alice', $first->name);
        self::assertSame(5, $first->gamesPlayed);
        self::assertSame(15.0, $first->scoreAverage);

        /** @var PlayerStatsDto $second */
        $second = $result[1];
        self::assertSame(2, $second->playerId);
        self::assertSame('bob', $second->name);
        self::assertSame(3, $second->gamesPlayed);
        self::assertSame(0.0, $second->scoreAverage);
    }

    public function testGetPlayerStatsForPlayerMapsThePlayersRowLikeTheList(): void
    {
        $this->playerStatisticsRepository
            ->expects(self::once())
            ->method('getPlayerStatisticsForPlayer')
            ->with(1)
            ->willReturn([
                'playerId' => 1,
                'username' => 'alice',
                'gamesPlayed' => '5',
                'totalValue' => '150.0',
                'dartsThrown' => '30',
                'scoreAverage' => '15.0',
            ]);

        $result = $this->service->getPlayerStatsForPlayer(1);

        self::assertNotNull($result);
        self::assertSame(1, $result->playerId);
        self::assertSame('alice', $result->name);
        self::assertSame(5, $result->gamesPlayed);
        self::assertSame(15.0, $result->scoreAverage);
    }

    public function testGetPlayerStatsForPlayerIsNullWithoutAFinishedRound(): void
    {
        $this->playerStatisticsRepository
            ->expects(self::once())
            ->method('getPlayerStatisticsForPlayer')
            ->with(1)
            ->willReturn(null);

        self::assertNull($this->service->getPlayerStatsForPlayer(1));
    }
}
