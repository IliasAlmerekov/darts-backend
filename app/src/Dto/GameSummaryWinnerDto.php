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
    /**
     * @param int         $id
     * @param string|null $username
     */
    public function __construct(
        public int $id,
        public ?string $username,
    ) {
    }
}
