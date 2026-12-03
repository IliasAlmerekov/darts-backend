<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Game;
use App\Entity\RoundThrows;

/** Carries the recorded throw and its game. */
final readonly class ThrowRecordingResultDto
{
    public function __construct(public RoundThrows $latestThrow, public Game $game)
    {
    }
}
