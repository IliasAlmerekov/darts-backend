<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\ParticipantTotalsDto;
use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\RoundThrows;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Override;

/**
 * Player statistics read from the throws: per-game participant totals, the three-dart
 * average per registered player, and a player's throws in the games that count.
 */
final readonly class PlayerStatisticsRepository implements PlayerStatisticsRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Each participant's turns, darts thrown and points in several games. A turn is one
     * participant's throws within one round. A turn with a bust scores 0 and counts as 3 darts;
     * any other turn counts the darts actually thrown.
     *
     * @param list<int> $gameIds
     *
     * @return array<int, array<int, ParticipantTotalsDto>> per game id, then player id
     */
    #[Override]
    public function getParticipantTotalsForGames(array $gameIds): array
    {
        if ([] === $gameIds) {
            return [];
        }

        /** @var list<array{gameId:int|string,playerId:int|string,turns:int|string,dartsThrown:int|string,totalValue:int|string|null}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    turn.gameId AS gameId,
                    turn.playerId AS playerId,
                    COUNT(*) AS turns,
                    SUM(CASE WHEN turn.hasBust THEN 3 ELSE turn.darts END) AS dartsThrown,
                    SUM(CASE WHEN turn.hasBust THEN 0 ELSE turn.points END) AS totalValue
                FROM (
                    SELECT
                        rt.game_id AS gameId,
                        rt.player_id AS playerId,
                        MAX(rt.is_bust) AS hasBust,
                        COUNT(*) AS darts,
                        SUM(rt.value) AS points
                    FROM round_throws rt
                    WHERE rt.game_id IN (:gameIds)
                    GROUP BY rt.game_id, rt.player_id, rt.round_id
                ) turn
                GROUP BY turn.gameId, turn.playerId
                SQL,
            ['gameIds' => $gameIds],
            ['gameIds' => ArrayParameterType::INTEGER],
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['gameId']][(int) $row['playerId']] = new ParticipantTotalsDto(
                turns: (int) $row['turns'],
                dartsThrown: (int) $row['dartsThrown'],
                totalScore: (float) $row['totalValue'],
            );
        }

        return $map;
    }

    /**
     * Aggregated player statistics over the turns of finished games: the three-dart average per
     * registered player.
     *
     * @return array<int, array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * }>
     */
    #[Override]
    public function getPlayerStatistics(int $limit, int $offset, string $sortField = 'average', string $direction = 'DESC'): array
    {
        return $this->fetchPlayerStatistics(null, $limit, $offset, $sortField, $direction);
    }

    /**
     * The getPlayerStatistics() row of one player, or null when the player threw nothing in a
     * finished game.
     *
     * @return array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * }|null
     */
    #[Override]
    public function getPlayerStatisticsForPlayer(int $playerId): ?array
    {
        return $this->fetchPlayerStatistics($playerId)[0] ?? null;
    }

    /**
     * Every throw of the player, oldest first, in the games getPlayerStatisticsForPlayer()
     * counts: finished games in which the player threw. Each row carries its
     * game's start score, out rule and the player's placement in that game.
     *
     * The rows arrive one at a time and the query runs at the first one. They stay on the driver's
     * default buffered mode, so another query can run on this connection before the last row.
     *
     * shortcut: reads every throw of the player on each Profile read, so the time grows with the
     * games played, and the driver's buffer keeps about 60 bytes per throw, which reaches
     * memory_limit = 64M at about 900,000 throws; materialise the statistics once a Profile read
     * gets slow or a player's history nears that size.
     *
     * @return iterable<int, array{
     *     gameId:int,
     *     roundId:int,
     *     value:int,
     *     isDouble:bool,
     *     isTriple:bool,
     *     isBust:bool,
     *     score:int,
     *     startScore:int,
     *     outRule:OutRule,
     *     placement:int|null
     * }>
     */
    #[Override]
    public function findThrowsInCountedGamesForPlayer(int $playerId): iterable
    {
        /** @var iterable<array{gameId:int|string, roundId:int|string, value:int|string, isDouble:bool|int|string, isTriple:bool|int|string, isBust:bool|int|string, score:int|string, startScore:int|string, outRule:string, placement:int|string|null}> $rows */
        $rows = $this->entityManager->getConnection()->iterateAssociative(
            <<<'SQL'
                SELECT
                    rt.game_id AS gameId,
                    rt.round_id AS roundId,
                    rt.value AS value,
                    rt.is_double AS isDouble,
                    rt.is_triple AS isTriple,
                    rt.is_bust AS isBust,
                    rt.score AS score,
                    g.start_score AS startScore,
                    g.out_rule AS outRule,
                    gp.placement AS placement
                FROM round_throws rt
                INNER JOIN game g ON g.game_id = rt.game_id
                LEFT JOIN game_players gp ON gp.game_id = rt.game_id AND gp.player_id = rt.player_id
                WHERE rt.player_id = :playerId
                  AND g.status = :status
                ORDER BY rt.throw_id ASC
                SQL,
            ['playerId' => $playerId, 'status' => GameStatus::Finished->value],
            ['playerId' => ParameterType::INTEGER, 'status' => ParameterType::STRING],
        );

        foreach ($rows as $row) {
            yield [
                'gameId' => (int) $row['gameId'],
                'roundId' => (int) $row['roundId'],
                'value' => (int) $row['value'],
                'isDouble' => (bool) $row['isDouble'],
                'isTriple' => (bool) $row['isTriple'],
                'isBust' => (bool) $row['isBust'],
                'score' => (int) $row['score'],
                'startScore' => (int) $row['startScore'],
                'outRule' => OutRule::from($row['outRule']),
                'placement' => null !== $row['placement'] ? (int) $row['placement'] : null,
            ];
        }
    }

    /**
     * Counts distinct registered players who threw in finished games.
     */
    #[Override]
    public function countPlayersWithStatistics(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(DISTINCT u.id)')
            ->from(RoundThrows::class, 'rt')
            ->innerJoin('rt.player', 'u')
            ->innerJoin('rt.game', 'g')
            ->andWhere('g.status = :status')
            ->andWhere('u.isGuest = false')
            ->setParameter('status', GameStatus::Finished)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<array{gameId:int,finishedAt:DateTimeImmutable|null}>
     */
    #[Override]
    public function findRecentFinishedForPlayer(int $playerId, int $limit): array
    {
        /** @var list<array{gameId:int|string,finishedAt:DateTimeImmutable|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('g.gameId AS gameId', 'g.finishedAt AS finishedAt', 'COALESCE(g.finishedAt, g.date) AS HIDDEN sortedAt')
            ->from(Game::class, 'g')
            ->innerJoin(GamePlayers::class, 'gp', 'WITH', 'gp.game = g')
            ->andWhere('gp.player = :playerId')
            ->andWhere('g.status = :status')
            ->setParameter('playerId', $playerId)
            ->setParameter('status', GameStatus::Finished)
            ->orderBy('sortedAt', 'DESC')
            ->addOrderBy('g.gameId', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['gameId' => (int) $row['gameId'], 'finishedAt' => $row['finishedAt']],
            $rows
        );
    }

    /**
     * Aggregates the turns of finished games per registered player. Both public
     * statistics reads share this query, so the admin list and a player's Profile agree.
     * The username column is the player's name under PlayerDisplayName::forUser(): the display
     * name, else the username, trimmed.
     *
     * @param int|null $playerId  only this player's row, or every player's
     * @param int|null $limit     page size, or every row
     * @param string   $sortField 'gamesPlayed', 'name' (the returned username), or the score average; ties follow the player id
     *
     * @return array<int, array{
     *     playerId:int,
     *     username:string,
     *     gamesPlayed:string,
     *     totalValue:string,
     *     dartsThrown:string,
     *     scoreAverage:float|string|null
     * }>
     */
    private function fetchPlayerStatistics(
        ?int $playerId,
        ?int $limit = null,
        int $offset = 0,
        string $sortField = 'average',
        string $direction = 'DESC',
    ): array {
        $orderColumn = match ($sortField) {
            'gamesPlayed' => 'gamesPlayed',
            'name' => 'username',
            default => 'scoreAverage',
        };
        $direction = 'ASC' === strtoupper($direction) ? 'ASC' : 'DESC';
        $parameters = ['status' => GameStatus::Finished->value];
        $types = ['status' => ParameterType::STRING];
        $playerFilter = '';
        if (null !== $playerId) {
            $playerFilter = 'AND rt.player_id = :playerId';
            $parameters['playerId'] = $playerId;
            $types['playerId'] = ParameterType::INTEGER;
        }
        $page = '';
        if (null !== $limit) {
            $page = 'LIMIT :limit OFFSET :offset';
            $parameters += ['limit' => $limit, 'offset' => $offset];
            $types += ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER];
        }

        $connection = $this->entityManager->getConnection();
        $userTable = $connection->getDatabasePlatform()->quoteSingleIdentifier('user');
        $sql = sprintf(
            <<<'SQL'
                SELECT
                    player_turns.playerId AS playerId,
                    player_turns.username AS username,
                    COUNT(DISTINCT player_turns.gameId) AS gamesPlayed,
                    SUM(player_turns.turnTotal) AS totalValue,
                    SUM(player_turns.turnDarts) AS dartsThrown,
                    (
                        CAST(SUM(player_turns.turnTotal) AS DOUBLE) * 3 /
                        NULLIF(SUM(player_turns.turnDarts), 0)
                    ) AS scoreAverage
                FROM (
                    SELECT
                        rt.player_id AS playerId,
                        %s AS username,
                        rt.game_id AS gameId,
                        CASE WHEN MAX(rt.is_bust) THEN 0 ELSE SUM(rt.value) END AS turnTotal,
                        CASE WHEN MAX(rt.is_bust) THEN 3 ELSE COUNT(*) END AS turnDarts
                    FROM round_throws rt
                    INNER JOIN game g ON g.game_id = rt.game_id
                    INNER JOIN %s u ON u.id = rt.player_id
                    WHERE g.status = :status
                      AND u.is_guest = FALSE
                      %s
                    GROUP BY rt.player_id, u.display_name, u.username, rt.game_id, rt.round_id
                ) player_turns
                GROUP BY player_turns.playerId, player_turns.username
                ORDER BY %s %s, playerId ASC
                %s
                SQL,
            PlayerDisplayNameExpression::sql(null, 'u'),
            $userTable,
            $playerFilter,
            $orderColumn,
            $direction,
            $page,
        );

        /** @var array<int, array{
         *     playerId:int,
         *     username:string,
         *     gamesPlayed:string,
         *     totalValue:string,
         *     dartsThrown:string,
         *     scoreAverage:float|string|null
         * }> $rows
         */
        $rows = $connection->fetchAllAssociative($sql, $parameters, $types);

        return $rows;
    }
}
