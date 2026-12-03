<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\GameResponseDto;
use App\Dto\ThrowAckDto;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Entity\RoundThrows;
use App\Exception\Game\GameIdMissingException;

/**
 * Builds the game state view: the game response DTO, the active player, and the state version.
 *
 * @phpstan-type RoundStateSnapshot array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
 */
interface GameStateReaderInterface
{
    /**
     * Create a complete game response DTO from a game entity.
     * Includes all players, their scores, throw history, and game settings.
     *
     * @param Game $game The game entity
     *
     * @return GameResponseDto Complete game data transfer object
     *
     * @throws GameIdMissingException If game ID is null
     */
    public function createGameDto(Game $game): GameResponseDto;

    /**
     * Build a stable version hash for quick game-state change detection.
     * Used by clients that poll frequently to skip unchanged payloads.
     *
     * @param Game     $game          The game entity
     * @param int|null $latestThrowId Already-known latest throw id to avoid redundant lookup
     *
     * @return string Deterministic version hash for the current game state
     */
    public function stateVersion(Game $game, ?int $latestThrowId = null): string;

    public function buildThrowAck(Game $game, ?RoundThrows $throw): ThrowAckDto;

    public function buildUndoAck(Game $game, ?RoundThrows $throw): UndoAckDto;
}
