<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Compact scoreboard row used in delta updates.
 *
 * @serialized
 */
final class ScoreboardPlayerDeltaDto
{
    public function __construct(
        public int $playerId,
        public string $name,
        public int $score,
        public ?int $position,
        public ?int $placement,
        public bool $isActive,
        public bool $isGuest,
        public ?bool $isBust = null,
    ) {
    }
}
