<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Entity\Game;

/**
 * Interface for the GameAbortService.
 */
interface GameAbortServiceInterface
{
    /**
     * Aborts a game by setting its status to aborted.
     */
    public function abortGame(Game $game): void;
}
