<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Game;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @phpstan-immutable
 * This class is used to serialize game start request
 */
final class StartGameRequest
{
    #[Assert\Choice(choices: Game::ALLOWED_START_SCORES)]
    public ?int $startScore = null;
    #[Assert\Type('bool')]
    public ?bool $doubleOut = null;
    #[Assert\Type('bool')]
    public ?bool $tripleOut = null;
    /**
     * @var list<int>|null
     */
    #[Assert\Type('array')]
    #[Assert\Count(min: 2, max: Game::MAX_PARTICIPANTS)]
    #[Assert\All([
        new Assert\Type('integer'),
        new Assert\Positive(),
    ])]
    public ?array $playerPositions = null;
}
