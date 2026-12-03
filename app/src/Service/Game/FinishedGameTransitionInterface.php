<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Entity\Game;

/** Transitions a finished game inside the caller's transaction. */
interface FinishedGameTransitionInterface
{
    public function assertCanReopen(Game $game): void;

    public function reopenFinished(Game $game): void;
}
