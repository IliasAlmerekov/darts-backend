<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Compact payload for a single recorded throw.
 *
 * @serialized
 */
final class ThrowDeltaDto
{
    public function __construct(
        public int $id,
        public int $playerId,
        public string $playerName,
        public int $value,
        public bool $isDouble,
        public bool $isTriple,
        public bool $isBust,
        public int $score,
        public int $roundNumber,
        public string $timestamp,
    ) {
    }
}
