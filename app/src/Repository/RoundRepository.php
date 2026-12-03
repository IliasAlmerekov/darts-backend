<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Round;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Override;

/**
 * @extends ServiceEntityRepository<Round>
 */
final class RoundRepository extends ServiceEntityRepository implements RoundRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Round::class);
    }

    #[Override]
    public function existsForGame(int $gameId): bool
    {
        return null !== $this->createQueryBuilder('r')
            ->select('r.roundId')
            ->andWhere('r.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
