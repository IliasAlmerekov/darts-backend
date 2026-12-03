<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\PlayerStatsDto;
use App\Repository\PlayerStatisticsRepositoryInterface;
use Override;

/**
 * Provides aggregated game statistics.
 */
final readonly class GameStatisticsService implements GameStatisticsServiceInterface
{
    public function __construct(private PlayerStatisticsRepositoryInterface $playerStatisticsRepository)
    {
    }

    /**
     * @return PlayerStatsDto[]
     */
    #[Override]
    public function getPlayerStats(int $limit, int $offset, string $sortField, string $sortDirection): array
    {
        $rows = $this->playerStatisticsRepository->getPlayerStatistics($limit, $offset, $sortField, $sortDirection);

        return array_map($this->createPlayerStatsDto(...), $rows);
    }

    #[Override]
    public function getPlayerStatsForPlayer(int $playerId): ?PlayerStatsDto
    {
        $row = $this->playerStatisticsRepository->getPlayerStatisticsForPlayer($playerId);

        return null !== $row ? $this->createPlayerStatsDto($row) : null;
    }

    /**
     * @param array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * } $row
     */
    private function createPlayerStatsDto(array $row): PlayerStatsDto
    {
        return new PlayerStatsDto(
            $row['playerId'],
            $row['username'],
            (int) $row['gamesPlayed'],
            null !== $row['scoreAverage'] ? (float) $row['scoreAverage'] : 0.0,
        );
    }
}
