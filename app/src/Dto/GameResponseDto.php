<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;

/**
 * This class is used to serialize game stats.
 *
 * @serialized
 */
final readonly class GameResponseDto
{
    /**
     * Discriminator the frontend uses to tell a full-state payload from an ack.
     */
    #[OA\Property(type: 'string', enum: ['full-state'], example: 'full-state')]
    public string $type;

    /**
     * @param list<PlayerResponseDto>                                     $players
     * @param array<string, int|bool|string|array<array-key, mixed>|null> $settings
     */
    public function __construct(public int $id, public string $status, public int $currentRound, public ?int $activePlayerId, public int $currentThrowCount, public array $players, public ?int $winnerId, public array $settings)
    {
        $this->type = 'full-state';
    }
}
