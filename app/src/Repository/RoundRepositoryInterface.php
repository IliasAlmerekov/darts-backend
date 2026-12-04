<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * Contract for round repository.
 */
interface RoundRepositoryInterface
{
    /**
     * @param array<string, mixed>       $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object;

    public function existsForGame(int $gameId): bool;
}
