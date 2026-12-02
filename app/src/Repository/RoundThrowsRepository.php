<?php
/**
 * This file is part of the darts backend.
 *
 * @license Proprietary
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Round;
use App\Entity\RoundThrows;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RoundThrows>
 */
final class RoundThrowsRepository extends ServiceEntityRepository implements RoundThrowsRepositoryInterface
{
    /**
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoundThrows::class);
    }

    /**
     * @param int $gameId
     *
     * @return RoundThrows|null
     */
    #[\Override]
    public function findEntityLatestForGame(int $gameId): ?RoundThrows
    {
        return $this->createQueryBuilder('rt')
            ->andWhere('rt.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->orderBy('rt.throwId', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param int $gameId
     * @param int $playerId
     *
     * @return RoundThrows|null
     */
    #[\Override]
    public function findLatestForGameAndPlayer(int $gameId, int $playerId): ?RoundThrows
    {
        return $this->createQueryBuilder('rt')
            ->andWhere('rt.game = :gameId')
            ->andWhere('rt.player = :playerId')
            ->setParameter('gameId', $gameId)
            ->setParameter('playerId', $playerId)
            ->orderBy('rt.throwId', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param int $gameId
     * @param int $playerId
     * @param int $throwId
     *
     * @return RoundThrows|null
     */
    #[\Override]
    public function findLatestForGameAndPlayerBeforeThrow(int $gameId, int $playerId, int $throwId): ?RoundThrows
    {
        return $this->createLatestBeforeThrowQueryBuilder($gameId, $throwId)
            ->andWhere('rt.player = :playerId')
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param int $gameId
     *
     * @return list<RoundThrows>
     */
    #[\Override]
    public function findByGameIdOrdered(int $gameId): array
    {
        /** @var list<RoundThrows> $throws */
        $throws = $this->createQueryBuilder('rt')
            ->addSelect('r', 'u')
            ->innerJoin('rt.round', 'r')
            ->innerJoin('rt.player', 'u')
            ->andWhere('rt.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->orderBy('r.roundNumber', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->addOrderBy('rt.throwNumber', 'ASC')
            ->addOrderBy('rt.throwId', 'ASC')
            ->getQuery()
            ->getResult();

        return $throws;
    }

    /**
     * @param int $gameId
     * @param int $roundNumber
     *
     * @return array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
     */
    #[\Override]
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
     * @param int $gameId
     *
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    #[\Override]
    public function findRoundHistoryForGame(int $gameId): array
    {
        $rows = $this->createGameStateThrowQueryBuilder()
            ->andWhere('rt.game = :gameId')
            ->setParameter('gameId', $gameId)
            ->orderBy('r.roundNumber', 'ASC')
            ->addOrderBy('rt.player', 'ASC')
            ->addOrderBy('rt.throwNumber', 'ASC')
            ->addOrderBy('rt.throwId', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $this->normalizeGameStateThrowRows($rows);
    }

    /**
     * @param int $gameId
     * @param int $roundNumber
     *
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    #[\Override]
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

        return $this->normalizeGameStateThrowRows($rows);
    }

    /**
     * Returns average throw value per round for each player in a game.
     *
     * @param int $gameId
     *
     * @return array<int, array<string, mixed>>
     */
    #[\Override]
    public function getRoundAveragesForGame(int $gameId): array
    {
        return $this->createQueryBuilder('rt')
            ->select(
                'IDENTITY(rt.player) AS playerId',
                'r.roundNumber AS roundNumber',
                'AVG(rt.value) AS average'
            )
            ->innerJoin('rt.round', 'r')
            ->andWhere('IDENTITY(rt.game) = :gameId')
            ->setParameter('gameId', $gameId)
            ->groupBy('playerId', 'r.roundNumber')
            ->orderBy('r.roundNumber', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @return QueryBuilder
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

    /**
     * @param int $gameId
     * @param int $throwId
     *
     * @return QueryBuilder
     */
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
     * @return array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     */
    private function normalizeGameStateThrowRows(array $rows): array
    {
        return array_map(static function (array $row): array {
            return [
                'playerId' => (int) $row['playerId'],
                'roundNumber' => (int) $row['roundNumber'],
                'throwNumber' => (int) $row['throwNumber'],
                'value' => (int) $row['value'],
                'isDouble' => isset($row['isDouble']) ? (bool) $row['isDouble'] : false,
                'isTriple' => isset($row['isTriple']) ? (bool) $row['isTriple'] : false,
                'isBust' => isset($row['isBust']) ? (bool) $row['isBust'] : false,
            ];
        }, $rows);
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
            $playerId = (int) ($this->resolveSnapshotRowValue($row, 'playerId') ?? 0);
            if ($playerId <= 0) {
                continue;
            }

            $lastThrowNumber = $this->resolveSnapshotRowValue($row, 'lastThrowNumber');
            $lastThrowValue = $this->resolveSnapshotRowValue($row, 'lastThrowValue');

            $snapshot[$playerId] = [
                'throwsCount' => (int) ($this->resolveSnapshotRowValue($row, 'throwsCount') ?? 0),
                'lastThrowNumber' => null !== $lastThrowNumber ? (int) $lastThrowNumber : null,
                'lastThrowValue' => null !== $lastThrowValue ? (int) $lastThrowValue : null,
                'lastThrowBust' => (bool) ($this->resolveSnapshotRowValue($row, 'lastThrowBust') ?? false),
                'nonBustPoints' => (int) ($this->resolveSnapshotRowValue($row, 'nonBustPoints') ?? 0),
            ];
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $row
     * @param string               $key
     *
     * @return mixed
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
