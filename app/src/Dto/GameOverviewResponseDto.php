<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Response DTO for finished games overview.
 *
 * @phpstan-type GameOverviewItems = list<GameOverviewItemDto>
 *
 * @serialized
 */
final class GameOverviewResponseDto
{
    /**
     * @param int                       $limit
     * @param int                       $offset
     * @param int                       $total
     * @param list<GameOverviewItemDto> $items
     */
    public function __construct(
        public int $limit,
        public int $offset,
        public int $total,
        public array $items,
    ) {
    }
}
