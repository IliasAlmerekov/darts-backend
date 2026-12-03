<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\ThrowAckDto;
use App\Dto\ThrowRequest;
use App\Dto\UndoAckDto;
use App\Entity\Game;

/**
 * Interface for game throw service operations.
 */
interface GameThrowServiceInterface
{
    /**
     * Record a throw and build its acknowledgement while the game is locked.
     */
    public function recordThrowAck(int $gameId, ThrowRequest $dto, GameStateReaderInterface $reader): ThrowAckDto;

    /**
     * Undo a throw and build its acknowledgement while the game is locked.
     */
    public function undoThrowAck(Game $game, GameStateReaderInterface $reader): UndoAckDto;
}
