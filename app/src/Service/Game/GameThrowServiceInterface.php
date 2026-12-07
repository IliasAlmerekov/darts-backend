<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\ThrowAckDto;
use App\Dto\ThrowRequest;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Exception\Game\GameStateVersionMismatchException;

/**
 * Interface for game throw service operations.
 */
interface GameThrowServiceInterface
{
    /**
     * Record a throw and build its acknowledgement while the game is locked.
     *
     * @param StateVersionCondition|null $expected the If-Match condition; null records without one
     *
     * @throws GameStateVersionMismatchException when the locked game's state version does not match $expected
     */
    public function recordThrowAck(int $gameId, ThrowRequest $dto, GameStateReaderInterface $reader, ?StateVersionCondition $expected = null): ThrowAckDto;

    /**
     * Undo a throw and build its acknowledgement while the game is locked.
     *
     * @param StateVersionCondition|null $expected the If-Match condition; null undoes without one
     *
     * @throws GameStateVersionMismatchException when the locked game's state version does not match $expected
     */
    public function undoThrowAck(Game $game, GameStateReaderInterface $reader, ?StateVersionCondition $expected = null): UndoAckDto;
}
