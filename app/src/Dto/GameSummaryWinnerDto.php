<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * @phpstan-immutable
 * Winner DTO for game summary responses.
 *
 * @serialized
 */
final class GameSummaryWinnerDto
{
    public function __construct(
        public int $id,
        public ?string $username,
    ) {
    }
}
