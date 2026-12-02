<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;

/**
 * @phpstan-immutable
 * This class is used to serialize game stats
 *
 * @serialized
 */
final class GameResponseDto
{
    /**
     * Discriminator the frontend uses to tell a full-state payload from an ack.
     */
    #[OA\Property(type: 'string', enum: ['full-state'], example: 'full-state')]
    public string $type = 'full-state';

    /**
     * @param int                                       $id
     * @param string                                    $status
     * @param int                                       $currentRound
     * @param int|null                                  $activePlayerId
     * @param int                                       $currentThrowCount
     * @param list<PlayerResponseDto>                   $players
     * @param int|null                                  $winnerId
     * @param array<string, int|bool|string|array|null> $settings
     */
    public function __construct(public int $id, public string $status, public int $currentRound, public ?int $activePlayerId, public int $currentThrowCount, public array $players, public ?int $winnerId, public array $settings)
    {
    }
}
