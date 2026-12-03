<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RoundThrows;

/**
 * Contract for round throws repository.
 */
interface RoundThrowsRepositoryInterface
{
    /**
     * @param array<string, mixed>       $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object;

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria): int;

    public function findEntityLatestForGame(int $gameId): ?RoundThrows;

    public function findLatestForGameAndPlayer(int $gameId, int $playerId): ?RoundThrows;

    public function findLatestForGameAndPlayerBeforeThrow(int $gameId, int $playerId, int $throwId): ?RoundThrows;

    /**
     * @return array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
     */
    public function findCurrentRoundStateSnapshot(int $gameId, int $roundNumber): array;

    /**
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    public function findRoundHistoryForGame(int $gameId): array;

    /**
     * The throws of the given round plus each player's latest throw, in round-history order.
     *
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    public function findRoundAndLatestThrowsForGame(int $gameId, int $roundNumber): array;
}
