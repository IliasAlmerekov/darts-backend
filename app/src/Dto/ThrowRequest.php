<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request payload to record a throw.
 */
final class ThrowRequest
{
    #[Assert\NotNull]
    #[Assert\Positive]
    public ?int $playerId = null;
    #[Assert\NotNull]
    #[Assert\Range(min: 0, max: 60)]
    public ?int $value = null;
    #[Assert\Type('bool')]
    public ?bool $isDouble = null;
    #[Assert\Type('bool')]
    public ?bool $isTriple = null;
}
