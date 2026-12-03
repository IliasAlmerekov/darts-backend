<?php

declare(strict_types=1);

namespace App\Service\Game;

/** Result of scoring one dart. */
final readonly class ThrowScore
{
    public function __construct(public int $value, public int $score, public bool $bust)
    {
    }
}
