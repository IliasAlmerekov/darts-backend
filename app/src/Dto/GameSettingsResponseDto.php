<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * @phpstan-immutable
 * Lightweight DTO for game settings reads.
 *
 * @serialized
 */
final class GameSettingsResponseDto
{
    public function __construct(
        public int $gameId,
        public int $startScore,
        public bool $doubleOut,
        public bool $tripleOut,
        public string $status,
    ) {
    }
}
