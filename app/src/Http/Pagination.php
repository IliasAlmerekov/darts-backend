<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Normalizes and stores pagination parameters.
 *
 * @phpstan-immutable
 */
final readonly class Pagination
{
    public function __construct(
        public int $limit,
        public int $offset,
    ) {
    }

    /**
     * @param int $defaultLimit Used when $limit <= 0
     */
    public static function from(int $limit, int $offset, int $defaultLimit = 20, int $maxLimit = 100): self
    {
        $limitValue = $limit > 0 ? $limit : $defaultLimit;
        $limitValue = max(1, min($maxLimit, $limitValue));
        $offsetValue = max(0, $offset);

        return new self($limitValue, $offsetValue);
    }
}
