<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RoundThrows;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Override;

/**
 * @extends ServiceEntityRepository<RoundThrows>
 */
final class RoundThrowsRepository extends ServiceEntityRepository implements RoundThrowsRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoundThrows::class);
    }

    #[Override]
    public function findEntityLatestForGame(int $gameId): ?RoundThrows
    {
        $result = $this->createQueryBuilder('rt')
            ->andWhere('rt.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->orderBy('rt.throwId', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof RoundThrows ? $result : null;
    }

    #[Override]
    public function findLatestForGameAndPlayer(int $gameId, int $playerId): ?RoundThrows
    {
        $result = $this->createQueryBuilder('rt')
            ->andWhere('rt.game = :gameId')
            ->andWhere('rt.player = :playerId')
            ->setParameter('gameId', $gameId)
            ->setParameter('playerId', $playerId)
            ->orderBy('rt.throwId', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof RoundThrows ? $result : null;
    }

    #[Override]
    public function findLatestForGameAndPlayerBeforeThrow(int $gameId, int $playerId, int $throwId): ?RoundThrows
    {
        $result = $this->createLatestBeforeThrowQueryBuilder($gameId, $throwId)
            ->andWhere('rt.player = :playerId')
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof RoundThrows ? $result : null;
    }

    /**
     * @return array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
     */
    #[Override]
    public function findCurrentRoundStateSnapshot(int $gameId, int $roundNumber): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $roundTable = $connection->getDatabasePlatform()->quoteSingleIdentifier('round');

        $rows = $connection->fetchAllAssociative(
            sprintf(
                <<<'SQL'
                    SELECT
                        round_state.playerId AS playerId,
                        round_state.throwsCount AS throwsCount,
                        round_state.nonBustPoints AS nonBustPoints,
                        latest.throw_number AS lastThrowNumber,
                        latest.value AS lastThrowValue,
                        latest.is_bust AS lastThrowBust
                    FROM (
                        SELECT
                            rt.player_id AS playerId,
                            COUNT(rt.throw_id) AS throwsCount,
                            SUM(CASE WHEN rt.is_bust = 0 THEN COALESCE(rt.value, 0) ELSE 0 END) AS nonBustPoints,
                            MAX(rt.throw_id) AS lastThrowId
                        FROM round_throws rt
                        INNER JOIN %s r ON r.round_id = rt.round_id
                        WHERE rt.game_id = :gameId
                          AND r.round_number = :roundNumber
                        GROUP BY rt.player_id
                    ) round_state
                    INNER JOIN round_throws latest ON latest.throw_id = round_state.lastThrowId
                    ORDER BY round_state.playerId ASC
                    SQL,
                $roundTable,
            ),
            [
                'gameId' => $gameId,
                'roundNumber' => $roundNumber,
            ],
            [
                'gameId' => ParameterType::INTEGER,
                'roundNumber' => ParameterType::INTEGER,
            ],
        );

        return $this->normalizeRoundStateSnapshotRows($rows);
    }

    /**
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    #[Override]
    public function findRoundHistoryForGame(int $gameId): array
    {
        /** @var array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $rows */
        $rows = $this->createGameStateThrowQueryBuilder()
            ->andWhere('rt.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->orderBy('r.roundNumber', 'ASC')
            ->addOrderBy('rt.player', 'ASC')
            ->addOrderBy('rt.throwNumber', 'ASC')
            ->addOrderBy('rt.throwId', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    #[Override]
    public function findRoundAndLatestThrowsForGame(int $gameId, int $roundNumber): array
    {
        // Throws are only appended or undone from the end, so a player's highest throw id is the
        // last row findRoundHistoryForGame() returns for that player.
        $latestThrowIds = $this->getEntityManager()->createQueryBuilder()
            ->select('MAX(latest.throwId)')
            ->from(RoundThrows::class, 'latest')
            ->andWhere('latest.game = :gameId')
            ->groupBy('latest.player')
            ->getDQL();

        /** @var array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $rows */
        $rows = $this->createGameStateThrowQueryBuilder()
            ->andWhere('rt.game = :gameId')
            ->andWhere(sprintf('r.roundNumber = :roundNumber OR rt.throwId IN (%s)', $latestThrowIds))
            ->setParameter('gameId', $gameId)
            ->setParameter('roundNumber', $roundNumber)
            ->orderBy('r.roundNumber', 'ASC')
            ->addOrderBy('rt.player', 'ASC')
            ->addOrderBy('rt.throwNumber', 'ASC')
            ->addOrderBy('rt.throwId', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * Array hydration converts the entity fields through their DBAL types (int and bool).
     * IDENTITY() is hydrated as a string type, which passes pdo_mysql's native int through.
     */
    private function createGameStateThrowQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('rt')
            ->select(
                'IDENTITY(rt.player) AS playerId',
                'r.roundNumber AS roundNumber',
                'rt.throwNumber AS throwNumber',
                'rt.value AS value',
                'rt.isDouble AS isDouble',
                'rt.isTriple AS isTriple',
                'rt.isBust AS isBust'
            )
            ->innerJoin('rt.round', 'r');
    }

    private function createLatestBeforeThrowQueryBuilder(int $gameId, int $throwId): QueryBuilder
    {
        return $this->createQueryBuilder('rt')
            ->andWhere('rt.game = :gameId')
            ->andWhere('rt.throwId < :throwId')
            ->setParameter('gameId', $gameId)
            ->setParameter('throwId', $throwId)
            ->orderBy('rt.throwId', 'DESC')
            ->setMaxResults(1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
     */
    private function normalizeRoundStateSnapshotRows(array $rows): array
    {
        $snapshot = [];

        foreach ($rows as $row) {
            $playerId = $this->toInt($this->resolveSnapshotRowValue($row, 'playerId'));
            if ($playerId <= 0) {
                continue;
            }

            $snapshot[$playerId] = [
                'throwsCount' => $this->toInt($this->resolveSnapshotRowValue($row, 'throwsCount')),
                'lastThrowNumber' => $this->toNullableInt($this->resolveSnapshotRowValue($row, 'lastThrowNumber')),
                'lastThrowValue' => $this->toNullableInt($this->resolveSnapshotRowValue($row, 'lastThrowValue')),
                'lastThrowBust' => (bool) ($this->resolveSnapshotRowValue($row, 'lastThrowBust') ?? false),
                'nonBustPoints' => $this->toInt($this->resolveSnapshotRowValue($row, 'nonBustPoints')),
            ];
        }

        return $snapshot;
    }

    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function toNullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function resolveSnapshotRowValue(array $row, string $key): mixed
    {
        $snakeCaseKey = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $key));
        $candidates = [
            $key,
            strtolower($key),
            $snakeCaseKey,
            str_replace('_', '', $snakeCaseKey),
        ];

        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $row)) {
                return $row[$candidate];
            }
        }

        return null;
    }
}
