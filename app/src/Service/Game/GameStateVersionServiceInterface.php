<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Entity\Game;

/**
 * Builds a deterministic version hash for a game state.
 */
interface GameStateVersionServiceInterface
{
    public function buildStateVersion(Game $game, ?int $latestThrowId = null): string;
}
