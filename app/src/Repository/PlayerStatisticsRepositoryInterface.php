<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\ParticipantTotalsDto;
use App\Enum\OutRule;
use DateTimeImmutable;

/**
 * Contract for the player statistics reads.
 */
interface PlayerStatisticsRepositoryInterface
{
    /**
     * @param list<int> $gameIds
     *
     * @return array<int, array<int, ParticipantTotalsDto>> per game id, then player id
     */
    public function getParticipantTotalsForGames(array $gameIds): array;

    /**
     * @param string $sortField `average`, `gamesPlayed` or `name` (the returned username); ties follow the player id
     *
     * @return array<int, array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * }>
     */
    public function getPlayerStatistics(int $limit, int $offset, string $sortField = 'average', string $direction = 'DESC'): array;

    /**
     * @return array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * }|null
     */
    public function getPlayerStatisticsForPlayer(int $playerId): ?array;

    /**
     * @return iterable<int, array{
     *     gameId:int,
     *     roundId:int,
     *     value:int,
     *     isDouble:bool,
     *     isTriple:bool,
     *     isBust:bool,
     *     score:int,
     *     startScore:int,
     *     outRule:OutRule,
     *     placement:int|null
     * }>
     */
    public function findThrowsInCountedGamesForPlayer(int $playerId): iterable;

    public function countPlayersWithStatistics(): int;

    /**
     * The player's finished games, newest first by finishedAt, or by date when a game has no
     * finishedAt.
     *
     * @return list<array{gameId:int,finishedAt:DateTimeImmutable|null}>
     */
    public function findRecentFinishedForPlayer(int $playerId, int $limit): array;
}
