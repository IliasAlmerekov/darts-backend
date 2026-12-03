<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Game;
use App\Enum\GameStatus;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Contract for game repository.
 */
interface GameRepositoryInterface
{
    /**
     * @return list<array{
     *     id:int,
     *     date:DateTimeImmutable|null,
     *     finishedAt:DateTimeImmutable|null,
     *     playersCount:int,
     *     winnerName:string|null,
     *     winnerId:int|null,
     *     winnerRounds:int
     * }>
     */
    public function findFinishedOverview(int $limit, int $offset): array;

    /**
     * Returns the game's stored status, or null for a missing game. The scalar read skips the
     * identity map, so a long-lived request sees status changes other requests committed.
     */
    public function findStatus(int $gameId): ?GameStatus;

    /**
     * Loads a game and its seats by id under a pessimistic write lock. A game this request
     * already holds is reloaded with its seat collection, so both show what other
     * transactions committed before the lock. Must be called inside an open transaction.
     */
    public function findOneByGameIdWithSeatsForUpdate(int $gameId): ?Game;

    /**
     * Returns the game in the lobby; at most one exists (ADR 0003).
     */
    public function findOpenLobby(): ?Game;

    /**
     * Returns the game in the lobby and acquires a shared lock (FOR SHARE). Unlike a plain
     * read inside a transaction, the locking read also sees rows committed after the
     * transaction's snapshot was taken. Must be called inside a transaction.
     */
    public function findOpenLobbyForShare(): ?Game;

    /**
     * Inserts a game in the lobby through DBAL and returns its id. The insert bypasses the
     * EntityManager, because a failed flush would close it, and callers still need it after
     * the open lobby index rejects the insert.
     *
     * @throws UniqueConstraintViolationException When a game is already in the lobby
     */
    public function insertLobby(): int;

    /**
     * Sets every started game except $exceptGameId to aborted in one bulk update (ADR 0004).
     * The update bypasses the EntityManager, so loaded Game entities keep their old status.
     * Must be called inside the request's transaction.
     */
    public function abortStartedGames(?int $exceptGameId = null): void;

    /**
     * Returns the id of the newest game, whatever its status, with a shared lock (FOR SHARE).
     * The locking read sees games committed after the transaction's snapshot and blocks new
     * games until the transaction ends. Must be called inside a transaction.
     */
    public function findHighestGameId(): ?int;

    /**
     * Returns the tablet game and the id of the last finished game.
     *
     * The tablet game is the game in the lobby or started. ADR 0003 and ADR 0004 allow at most
     * one; when more match, the one with the greatest game id wins. The last finished game is the
     * finished game with the latest finishedAt, so a reopened game that finishes again counts by
     * its new finishedAt. One statement reads both from one snapshot: two queries could see a game
     * finish in between and report it as the tablet game and as the last finished game at once.
     *
     * @return array{tabletGame:array{gameId:int,status:GameStatus}|null,lastFinishedGameId:int|null}
     */
    public function findTabletGameAndLastFinishedGameId(): array;

    public function countFinishedGames(): int;

    /**
     * The player's finished games, newest first by finishedAt, or by date when a game has no
     * finishedAt.
     *
     * @return list<array{gameId:int,finishedAt:DateTimeImmutable|null}>
     */
    public function findRecentFinishedForPlayer(int $playerId, int $limit): array;
}
