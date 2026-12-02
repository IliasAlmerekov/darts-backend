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
    /**
     * @param int    $gameId
     * @param int    $startScore
     * @param bool   $doubleOut
     * @param bool   $tripleOut
     * @param string $status
     */
    public function __construct(
        public int $gameId,
        public int $startScore,
        public bool $doubleOut,
        public bool $tripleOut,
        public string $status,
    ) {
    }
}
