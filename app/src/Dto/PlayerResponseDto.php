<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * This class is used to serialize player stats.
 *
 * @serialized
 */
final readonly class PlayerResponseDto
{
    public int $id;

    public string $name;

    public int $score;

    public bool $isActive;

    public bool $isBust;

    public ?int $position;

    public ?int $placement;

    public int $throwsInCurrentRound;

    /** @var list<ThrowResponseDto> */
    public array $currentRoundThrows;

    /** @var list<array{round:int, throws:list<ThrowResponseDto>}> */
    public array $roundHistory;

    public bool $isGuest;

    /**
     * @param array{
     *     id: int,
     *     name: string,
     *     score: int,
     *     isActive: bool,
     *     isBust: bool,
     *     position?: int|null,
     *     placement?: int|null,
     *     throwsInCurrentRound?: int,
     *     currentRoundThrows?: list<ThrowResponseDto>,
     *     roundHistory?: list<array{round:int, throws:list<ThrowResponseDto>}>,
     *     isGuest?: bool,
     * } $player
     */
    public function __construct(array $player)
    {
        $this->id = $player['id'];
        $this->name = $player['name'];
        $this->score = $player['score'];
        $this->isActive = $player['isActive'];
        $this->isBust = $player['isBust'];
        $this->position = $player['position'] ?? null;
        $this->placement = $player['placement'] ?? null;
        $this->throwsInCurrentRound = $player['throwsInCurrentRound'] ?? 0;
        $this->currentRoundThrows = $player['currentRoundThrows'] ?? [];
        $this->roundHistory = $player['roundHistory'] ?? [];
        $this->isGuest = $player['isGuest'] ?? false;
    }
}
