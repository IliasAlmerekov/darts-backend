<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GamePlayers;
use App\Enum\GameStatus;

/**
 * Contract for game players' repository.
 */
interface GamePlayersRepositoryInterface
{
    /**
     * @param array<string, mixed>       $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object;

    /**
     * @param array<string, mixed>       $criteria
     * @param array<string, string>|null $orderBy
     *
     * @return GamePlayers[]|array<object>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array;

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria): int;

    public function existsNameInGame(int $gameId, string $name): bool;

    /**
     * @return array<int, array{id:int|null,name:string|null,position:int|null,placement:int|null,isGuest:bool}>
     */
    public function findPlayersWithUserInfo(int $gameId): array;

    /**
     * @return GamePlayers[]
     */
    public function findByGameId(int $gameId): array;

    /**
     * @return array<int, array{playerId:int,name:string,position:int|null,placement:int|null,score:int|null,isGuest:bool}>
     */
    public function findGameStatePlayersByGameId(int $gameId): array;

    public function isPlayerInGame(int $gameId, int $playerId): bool;

    /**
     * The game the player joined most recently (highest GamePlayers id) among the games
     * they still sit in whose status is Lobby or Started, or null when there is none.
     *
     * @return array{gameId:int,status:GameStatus}|null
     */
    public function findCurrentGameForPlayer(int $playerId): ?array;

    /**
     * Loads the seats of several games with their players in one query.
     *
     * @param list<int> $gameIds
     *
     * @return array<int, list<GamePlayers>> seats per game id, in seat order
     */
    public function findByGameIds(array $gameIds): array;
}
