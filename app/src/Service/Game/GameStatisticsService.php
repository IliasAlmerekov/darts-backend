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
    /**
     * @param PlayerStatisticsRepositoryInterface $playerStatisticsRepository
     */
    public function __construct(private PlayerStatisticsRepositoryInterface $playerStatisticsRepository)
    {
    }

    /**
     * @param int    $limit
     * @param int    $offset
     * @param string $sortField
     * @param string $sortDirection
     *
     * @return PlayerStatsDto[]
     */
    #[Override]
    public function getPlayerStats(int $limit, int $offset, string $sortField, string $sortDirection): array
    {
        $rows = $this->playerStatisticsRepository->getPlayerStatistics($limit, $offset, $sortField, $sortDirection);

        return array_map(self::createPlayerStatsDto(...), $rows);
    }

    /**
     * @param int $playerId
     *
     * @return PlayerStatsDto|null
     */
    #[Override]
    public function getPlayerStatsForPlayer(int $playerId): ?PlayerStatsDto
    {
        $row = $this->playerStatisticsRepository->getPlayerStatisticsForPlayer($playerId);

        return null !== $row ? self::createPlayerStatsDto($row) : null;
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
     *
     * @return PlayerStatsDto
     */
    private static function createPlayerStatsDto(array $row): PlayerStatsDto
    {
        return new PlayerStatsDto(
            $row['playerId'],
            $row['username'],
            (int) $row['gamesPlayed'],
            null !== $row['scoreAverage'] ? (float) $row['scoreAverage'] : 0.0,
        );
    }
}
