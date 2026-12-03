<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\GameStatsController;
use App\Dto\GameOverviewResponseDto;
use App\Dto\PlayerStatsDto;
use App\Dto\PlayerStatsResponseDto;
use App\Repository\GameRepositoryInterface;
use App\Repository\PlayerStatisticsRepositoryInterface;
use App\Service\Game\GameStatisticsServiceInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[AllowMockObjectsWithoutExpectations]
final class GameStatsControllerTest extends TestCase
{
    private GameStatsController $controller;

    protected function setUp(): void
    {
        $this->controller = new GameStatsController();
        $this->controller->setContainer(self::createStub(ContainerInterface::class));
    }

    public function testGamesOverviewReturnsList(): void
    {
        $gameRepo = $this->createMock(GameRepositoryInterface::class);
        $gameRepo->expects(self::once())
            ->method('findFinishedOverview')
            ->with(10, 0)
            ->willReturn([
                [
                    'id' => 1,
                    'date' => new DateTimeImmutable('2026-03-10 00:00:00+00:00'),
                    'finishedAt' => new DateTimeImmutable('2026-03-10 12:34:56+00:00'),
                    'playersCount' => 2,
                    'winnerName' => 'winner',
                    'winnerId' => 7,
                    'winnerRounds' => 3,
                ],
            ]);
        $gameRepo->method('countFinishedGames')->willReturn(1);

        $response = $this->controller->gamesOverview($gameRepo, 10, 0);

        self::assertInstanceOf(GameOverviewResponseDto::class, $response);
        self::assertCount(1, $response->items);
        self::assertSame(1, $response->items[0]->id);
        self::assertSame('2026-03-10T00:00:00+00:00', $response->items[0]->date);
        self::assertSame('2026-03-10T12:34:56+00:00', $response->items[0]->finishedAt);
        self::assertSame('winner', $response->items[0]->winnerName);
        self::assertSame(3, $response->items[0]->winnerRounds);
    }

    public function testPlayerStatsReturnsData(): void
    {
        $statsService = $this->createMock(GameStatisticsServiceInterface::class);
        $statsService->method('getPlayerStats')->willReturn([new PlayerStatsDto(1, 'p', 1, 50.0)]);

        $playerStatisticsRepository = $this->createMock(PlayerStatisticsRepositoryInterface::class);
        $playerStatisticsRepository->method('countPlayersWithStatistics')->willReturn(1);

        $response = $this->controller->playerStats($statsService, $playerStatisticsRepository, 20, 0, 'average:desc');

        self::assertInstanceOf(PlayerStatsResponseDto::class, $response);
    }
}
