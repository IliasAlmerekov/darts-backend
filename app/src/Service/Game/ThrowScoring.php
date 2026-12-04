<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Enum\OutRule;
use App\Exception\Game\InvalidThrowException;

/** Calculates the score after one dart. */
final class ThrowScoring
{
    public static function score(int $score, int $earlierPoints, int $baseValue, bool $isDouble, bool $isTriple, OutRule $rule): ThrowScore
    {
        if ($isDouble && $isTriple) {
            throw new InvalidThrowException('Throw cannot be both double and triple at the same time.');
        }
        if (!DartThrow::isBoardSegment($baseValue, $isDouble, $isTriple)) {
            throw new InvalidThrowException(match (true) {
                $isTriple => 'Triple throws require a base value between 1 and 20.', $isDouble => 'Double throws require a base value between 1 and 20, or 25 for bull.', default => 'Single throws require a base value between 0 and 20, or 25 for bull.',
            });
        }
        $multiplier = match (true) {
            $isTriple => 3,
            $isDouble => 2,
            default => 1,
        };
        $value = $baseValue * $multiplier;
        $remaining = $score - $value;
        $bust = $remaining < 0
            || $rule->isDeadScore($remaining)
            || (0 === $remaining && !$rule->allowsCheckoutWith($isDouble, $isTriple));

        return new ThrowScore($value, $bust ? $score + $earlierPoints : $remaining, $bust);
    }
}
