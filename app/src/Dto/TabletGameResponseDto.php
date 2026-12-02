<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;

/**
 * @phpstan-immutable
 * The tablet game and the last finished game; each is null when there is none.
 *
 * @serialized
 */
#[OA\Schema(required: ['game', 'lastFinishedGameId'])]
final class TabletGameResponseDto
{
    /**
     * @param TabletGameDto|null $game
     * @param int|null           $lastFinishedGameId
     */
    public function __construct(
        public ?TabletGameDto $game,
        public ?int $lastFinishedGameId,
    ) {
    }
}
