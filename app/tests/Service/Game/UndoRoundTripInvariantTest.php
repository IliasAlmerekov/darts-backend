<?php

declare(strict_types=1);

namespace App\Tests\Service\Game;

use App\Dto\StartGameRequest;
use App\Dto\ThrowRequest;
use App\Dto\ThrowResponseDto;
use App\Entity\Game;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Service\Game\GameStartServiceInterface;
use App\Service\Game\GameStateReaderInterface;
use App\Service\Game\GameThrowServiceInterface;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Verifies the undo round-trip invariant: after any sequence of valid throws (normal throws,
 * turn/round boundaries, busts, dead scores, checkouts/finishes, and seeded random games),
 * undoing step-by-step restores the exact prior persisted and read-model game state.
 */
final class UndoRoundTripInvariantTest extends KernelTestCase
{
    private const string USER_PREFIX = 'undort';

    /**
     * @param list<array{value: int, double?: bool, triple?: bool}> $throws
     */
    #[DataProvider('deterministicSequencesProvider')]
    public function testDeterministicThrowSequencesRoundTripExactlyThroughUndo(
        int $playerCount,
        int $startScore,
        OutRule $outRule,
        array $throws,
        GameStatus $expectedFinalStatus,
    ): void {
        self::bootKernel();
        $this->authenticateAdmin();

        $gameId = $this->createAndStartGame($playerCount, $startScore, $outRule);
        $history = [];

        foreach ($throws as $index => $spec) {
            $snapshot = $this->captureState($gameId);
            $activePlayerId = $snapshot['dto']['activePlayerId'];
            self::assertIsInt($activePlayerId, sprintf('Step %d expected an active player before throwing.', $index));
            $history[] = $snapshot;

            $this->recordThrow($gameId, $activePlayerId, $spec['value'], $spec['double'] ?? false, $spec['triple'] ?? false);
        }

        $finalState = $this->captureState($gameId);
        self::assertSame($expectedFinalStatus->value, $finalState['db']['status']);

        for ($step = count($history) - 1; $step >= 0; --$step) {
            $this->undoLastThrow($gameId);
            self::assertSame(
                $history[$step],
                $this->captureState($gameId),
                sprintf('Undo step %d failed to restore exact prior game state.', $step),
            );
        }
    }

    /**
     * @return iterable<string, array{int, int, OutRule, list<array{value: int, double?: bool, triple?: bool}>, GameStatus}>
     */
    public static function deterministicSequencesProvider(): iterable
    {
        yield 'normal throws across turn boundary' => [
            2,
            301,
            OutRule::Single,
            [
                ['value' => 20],
                ['value' => 20, 'triple' => true],
                ['value' => 5],
                ['value' => 19, 'double' => true],
            ],
            GameStatus::Started,
        ];

        yield 'round boundary into round 2 and back' => [
            2,
            301,
            OutRule::Single,
            [
                ['value' => 20],
                ['value' => 19],
                ['value' => 18],
                ['value' => 17],
                ['value' => 16],
                ['value' => 15],
                ['value' => 20, 'triple' => true],
            ],
            GameStatus::Started,
        ];

        yield 'single-out bust and checkout finish' => [
            2,
            101,
            OutRule::Single,
            [
                ['value' => 20, 'triple' => true], // p1: 41
                ['value' => 20, 'double' => true], // p1: 1
                ['value' => 20],                   // p1: bust -> reverts to 101
                ['value' => 20, 'triple' => true], // p2: 41
                ['value' => 20, 'double' => true], // p2: 1
                ['value' => 1],                    // p2: checkout -> game finished
            ],
            GameStatus::Finished,
        ];

        yield 'double-out dead score, non-double bust, and double checkout' => [
            2,
            101,
            OutRule::Double,
            [
                ['value' => 20, 'triple' => true], // p1: 41
                ['value' => 20, 'double' => true], // p1: leaves dead score 1 -> bust -> reverts to 101
                ['value' => 20, 'triple' => true], // p2: 41
                ['value' => 20, 'double' => true], // p2: dead score 1 -> bust -> reverts to 101
                ['value' => 20, 'triple' => true], // p1 r2: 41
                ['value' => 1],                    // p1 r2: 40
                ['value' => 20, 'double' => true], // p1 r2: D20 checkout -> game finished
            ],
            GameStatus::Finished,
        ];

        yield 'triple-out dead score and triple checkout' => [
            2,
            101,
            OutRule::Triple,
            [
                ['value' => 20, 'triple' => true], // p1: 41
                ['value' => 13, 'triple' => true], // p1: leaves dead score 2 -> bust -> reverts to 101
                ['value' => 20, 'triple' => true], // p2: 41
                ['value' => 11],                   // p2: 30
                ['value' => 10, 'triple' => true], // p2: T10 checkout -> game finished
            ],
            GameStatus::Finished,
        ];

        yield 'three-player partial checkout, bust, and final checkout' => [
            3,
            101,
            OutRule::Single,
            [
                ['value' => 20, 'triple' => true], // p1: 41
                ['value' => 20, 'double' => true], // p1: 1
                ['value' => 1],                    // p1: checkout (placement 1), game stays Started
                ['value' => 20, 'triple' => true], // p2: 41
                ['value' => 20, 'triple' => true], // p2: bust -> reverts to 101
                ['value' => 20, 'triple' => true], // p3: 41
                ['value' => 20, 'double' => true], // p3: 1
                ['value' => 1],                    // p3: checkout (placement 2), p2 gets placement 3, game Finished
            ],
            GameStatus::Finished,
        ];
    }

    /**
     * @return iterable<string, array{int, int, OutRule}>
     */
    public static function seededRandomGamesProvider(): iterable
    {
        yield 'seed 42, 2 players, single out' => [42, 2, OutRule::Single];
        yield 'seed 1337, 2 players, double out' => [1337, 2, OutRule::Double];
        yield 'seed 2026, 3 players, triple out' => [2026, 3, OutRule::Triple];
    }

    #[DataProvider('seededRandomGamesProvider')]
    public function testSeededRandomGameSequenceRoundTripsThroughUndo(int $seed, int $playerCount, OutRule $outRule): void
    {
        self::bootKernel();
        $this->authenticateAdmin();

        $randomizer = new Randomizer(new Mt19937($seed));
        $gameId = $this->createAndStartGame($playerCount, 101, $outRule);
        $history = [];
        $observedMaxRound = 1;

        for ($i = 0; $i < 24; ++$i) {
            $state = $this->captureState($gameId);
            if (GameStatus::Finished->value === $state['db']['status']) {
                break;
            }

            $activePlayerId = $state['dto']['activePlayerId'];
            self::assertIsInt($activePlayerId);
            $history[] = $state;

            [$value, $isDouble, $isTriple] = $this->pickValidDart($randomizer);
            $this->recordThrow($gameId, $activePlayerId, $value, $isDouble, $isTriple);

            $afterThrow = $this->captureState($gameId);
            $observedMaxRound = max($observedMaxRound, $afterThrow['db']['round'] ?? 1);
        }

        self::assertNotEmpty($history);
        self::assertGreaterThanOrEqual(2, $observedMaxRound, 'Seeded walk should cross at least one round boundary.');

        for ($step = count($history) - 1; $step >= 0; --$step) {
            $this->undoLastThrow($gameId);
            self::assertSame(
                $history[$step],
                $this->captureState($gameId),
                sprintf('Seed %d: undo step %d diverged from recorded prior state.', $seed, $step),
            );
        }
    }

    /**
     * @return array{int, bool, bool}
     */
    private function pickValidDart(Randomizer $randomizer): array
    {
        $ring = $randomizer->getInt(0, 3);
        if (0 === $ring) {
            return [$randomizer->getInt(0, 20), false, false];
        }
        if (1 === $ring) {
            $value = 1 === $randomizer->getInt(1, 21) ? 25 : $randomizer->getInt(1, 20);

            return [$value, true, false];
        }
        if (2 === $ring) {
            return [$randomizer->getInt(1, 20), false, true];
        }

        return [25, false, false];
    }

    private function createAndStartGame(int $playerCount, int $startScore, OutRule $outRule): int
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStartScore($startScore)
            ->setOutRule($outRule)
            ->setStatus(GameStatus::Lobby);
        $entityManager->persist($game);

        for ($position = 1; $position <= $playerCount; ++$position) {
            $player = TestUserFactory::create($entityManager, self::USER_PREFIX, sprintf('p%d', $position), ['ROLE_PLAYER']);
            $seat = TestSeatFactory::create($player)
                ->setPosition($position)
                ->setScore($startScore)
                ->setIsWinner(false);
            $game->addGamePlayer($seat);
            $entityManager->persist($seat);
        }

        $entityManager->flush();
        $gameId = $game->getGameId();
        self::assertNotNull($gameId);

        $startRequest = $container->get(SerializerInterface::class)->deserialize(
            json_encode([
                'startScore' => $startScore,
                'doubleOut' => OutRule::Double === $outRule,
                'tripleOut' => OutRule::Triple === $outRule,
            ], JSON_THROW_ON_ERROR),
            StartGameRequest::class,
            'json',
        );
        $container->get(GameStartServiceInterface::class)->start($game, $startRequest);
        $entityManager->clear();

        return $gameId;
    }

    private function recordThrow(int $gameId, int $playerId, int $value, bool $isDouble, bool $isTriple): void
    {
        $container = self::getContainer();
        $dto = $container->get(SerializerInterface::class)->deserialize(
            json_encode([
                'playerId' => $playerId,
                'value' => $value,
                'isDouble' => $isDouble,
                'isTriple' => $isTriple,
            ], JSON_THROW_ON_ERROR),
            ThrowRequest::class,
            'json',
        );

        $container->get(GameThrowServiceInterface::class)->recordThrowAck(
            $gameId,
            $dto,
            $container->get(GameStateReaderInterface::class),
        );
        $container->get(EntityManagerInterface::class)->clear();
    }

    private function undoLastThrow(int $gameId): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $game = $entityManager->find(Game::class, $gameId);
        self::assertInstanceOf(Game::class, $game);

        $container->get(GameThrowServiceInterface::class)->undoThrowAck(
            $game,
            $container->get(GameStateReaderInterface::class),
        );
        $entityManager->clear();
    }

    /**
     * Captures both the raw database state and the GameStateReader read-model so any
     * divergence in scores, active player, round boundaries, bust marks, placements,
     * winner, or finishedAt is detected.
     *
     * @return array{
     *     db: array{
     *         status: string,
     *         round: int|null,
     *         hasFinishedAt: bool,
     *         winnerId: int|null,
     *         seats: list<array{playerId: int, position: int|null, score: int|null, placement: int|null, isWinner: bool}>,
     *         rounds: list<array{roundNumber: int, isFinished: bool}>,
     *         throws: list<array{roundNumber: int, playerId: int, throwNumber: int, value: int, score: int, isDouble: bool, isTriple: bool, isBust: bool}>
     *     },
     *     dto: array{
     *         status: string,
     *         currentRound: int,
     *         activePlayerId: int|null,
     *         winnerId: int|null,
     *         players: list<array{
     *             id: int,
     *             position: int|null,
     *             placement: int|null,
     *             score: int,
     *             isActive: bool,
     *             isBust: bool,
     *             throwsInCurrentRound: int,
     *             currentRoundThrows: list<array{value: int, isDouble: bool, isTriple: bool, isBust: bool}>,
     *             roundHistory: list<array{round: int, throws: list<array{value: int, isDouble: bool, isTriple: bool, isBust: bool}>}>
     *         }>
     *     }
     * }
     */
    private function captureState(int $gameId): array
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $entityManager = $container->get(EntityManagerInterface::class);

        $gameRow = $connection->fetchAssociative(
            'SELECT status, round, finished_at, winner_id FROM game WHERE game_id = ?',
            [$gameId],
        );
        self::assertIsArray($gameRow);

        $seatRows = $connection->fetchAllAssociative(
            'SELECT player_id, position, score, placement, is_winner FROM game_players WHERE game_id = ? ORDER BY position, player_id',
            [$gameId],
        );
        $seats = array_map(
            static fn (array $row): array => [
                'playerId' => is_numeric($row['player_id']) ? (int) $row['player_id'] : 0,
                'position' => is_numeric($row['position']) ? (int) $row['position'] : null,
                'score' => is_numeric($row['score']) ? (int) $row['score'] : null,
                'placement' => is_numeric($row['placement']) ? (int) $row['placement'] : null,
                'isWinner' => (bool) $row['is_winner'],
            ],
            $seatRows,
        );

        $roundRows = $connection->fetchAllAssociative(
            'SELECT round_number, finished_at FROM `round` WHERE game_id = ? ORDER BY round_number',
            [$gameId],
        );
        $rounds = array_map(
            static fn (array $row): array => [
                'roundNumber' => is_numeric($row['round_number']) ? (int) $row['round_number'] : 0,
                'isFinished' => null !== $row['finished_at'],
            ],
            $roundRows,
        );

        $throwRows = $connection->fetchAllAssociative(
            'SELECT r.round_number, rt.player_id, rt.throw_number, rt.value, rt.score, rt.is_double, rt.is_triple, rt.is_bust '
            .'FROM round_throws rt JOIN `round` r ON r.round_id = rt.round_id WHERE rt.game_id = ? ORDER BY rt.throw_id',
            [$gameId],
        );
        $throws = array_map(
            static fn (array $row): array => [
                'roundNumber' => is_numeric($row['round_number']) ? (int) $row['round_number'] : 0,
                'playerId' => is_numeric($row['player_id']) ? (int) $row['player_id'] : 0,
                'throwNumber' => is_numeric($row['throw_number']) ? (int) $row['throw_number'] : 0,
                'value' => is_numeric($row['value']) ? (int) $row['value'] : 0,
                'score' => is_numeric($row['score']) ? (int) $row['score'] : 0,
                'isDouble' => (bool) $row['is_double'],
                'isTriple' => (bool) $row['is_triple'],
                'isBust' => (bool) $row['is_bust'],
            ],
            $throwRows,
        );

        $entityManager->clear();
        $game = $entityManager->find(Game::class, $gameId);
        self::assertInstanceOf(Game::class, $game);
        $dto = $container->get(GameStateReaderInterface::class)->createGameDto($game);
        $entityManager->clear();

        $normalizeThrow = static fn (ThrowResponseDto $throw): array => [
            'value' => $throw->value,
            'isDouble' => $throw->isDouble,
            'isTriple' => $throw->isTriple,
            'isBust' => $throw->isBust,
        ];

        $dtoPlayers = array_map(
            static fn ($player): array => [
                'id' => $player->id,
                'position' => $player->position,
                'placement' => $player->placement,
                'score' => $player->score,
                'isActive' => $player->isActive,
                'isBust' => $player->isBust,
                'throwsInCurrentRound' => $player->throwsInCurrentRound,
                'currentRoundThrows' => array_map($normalizeThrow, $player->currentRoundThrows),
                'roundHistory' => array_map(
                    static fn (array $entry): array => [
                        'round' => $entry['round'],
                        'throws' => array_map($normalizeThrow, $entry['throws']),
                    ],
                    $player->roundHistory,
                ),
            ],
            $dto->players,
        );

        return [
            'db' => [
                'status' => is_string($gameRow['status']) ? $gameRow['status'] : '',
                'round' => is_numeric($gameRow['round']) ? (int) $gameRow['round'] : null,
                'hasFinishedAt' => null !== $gameRow['finished_at'],
                'winnerId' => is_numeric($gameRow['winner_id']) ? (int) $gameRow['winner_id'] : null,
                'seats' => $seats,
                'rounds' => $rounds,
                'throws' => $throws,
            ],
            'dto' => [
                'status' => $dto->status,
                'currentRound' => $dto->currentRound,
                'activePlayerId' => $dto->activePlayerId,
                'winnerId' => $dto->winnerId,
                'players' => $dtoPlayers,
            ],
        ];
    }

    private function authenticateAdmin(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $admin = TestUserFactory::create($entityManager, self::USER_PREFIX, 'admin', ['ROLE_ADMIN']);
        $entityManager->flush();

        $container->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles()),
        );
    }
}
