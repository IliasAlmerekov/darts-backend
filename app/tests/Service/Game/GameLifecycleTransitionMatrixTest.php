<?php

declare(strict_types=1);

namespace App\Tests\Service\Game;

use App\Dto\GameSettingsRequest;
use App\Dto\StartGameRequest;
use App\Dto\ThrowRequest;
use App\Entity\Game;
use App\Entity\Round;
use App\Entity\RoundThrows;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Exception\ApiHttpException;
use App\Exception\ErrorCode;
use App\Service\Game\GameAbortServiceInterface;
use App\Service\Game\GameFinishServiceInterface;
use App\Service\Game\GameReopenServiceInterface;
use App\Service\Game\GameSettingsServiceInterface;
use App\Service\Game\GameStartServiceInterface;
use App\Service\Game\GameStateReaderInterface;
use App\Service\Game\GameThrowServiceInterface;
use App\Service\Game\RematchServiceInterface;
use App\Service\Player\PlayerManagementServiceInterface;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Exhaustive service-level (GameStatus x action) transition matrix.
 *
 * Every GameStatus enum case must appear in the matrix. Allowed cells must reach the
 * documented target status; forbidden cells must throw the documented 409 ApiHttpException
 * without mutating any game, seat, round, or throw row in the database.
 */
final class GameLifecycleTransitionMatrixTest extends KernelTestCase
{
    private const string USER_PREFIX = 'statematrix';

    private const string ACTION_START = 'start';
    private const string ACTION_THROW = 'throw';
    private const string ACTION_UNDO = 'undo';
    private const string ACTION_FINISH = 'finish';
    private const string ACTION_ABORT = 'abort';
    private const string ACTION_REOPEN = 'reopen';
    private const string ACTION_REMATCH = 'rematch';
    private const string ACTION_UPDATE_SETTINGS = 'updateSettings';
    private const string ACTION_ADD_PLAYER = 'addPlayer';
    private const string ACTION_REMOVE_PLAYER = 'removePlayer';
    private const string ACTION_REORDER_SEATS = 'updatePlayerPositions';

    /**
     * @var array<string, array<string, GameStatus|ErrorCode>>
     */
    private const array TRANSITIONS = [
        self::ACTION_START => [
            GameStatus::Lobby->value => GameStatus::Started,
            GameStatus::Started->value => ErrorCode::GameStartNotAllowed,
            GameStatus::Finished->value => ErrorCode::GameStartNotAllowed,
            GameStatus::Aborted->value => ErrorCode::GameStartNotAllowed,
        ],
        self::ACTION_THROW => [
            GameStatus::Lobby->value => ErrorCode::GameThrowNotAllowed,
            GameStatus::Started->value => GameStatus::Started,
            GameStatus::Finished->value => ErrorCode::GameThrowNotAllowed,
            GameStatus::Aborted->value => ErrorCode::GameThrowNotAllowed,
        ],
        self::ACTION_UNDO => [
            GameStatus::Lobby->value => ErrorCode::GameThrowNotAllowed,
            GameStatus::Started->value => GameStatus::Started,
            GameStatus::Finished->value => GameStatus::Started,
            GameStatus::Aborted->value => ErrorCode::GameThrowNotAllowed,
        ],
        self::ACTION_FINISH => [
            GameStatus::Lobby->value => ErrorCode::GameFinishNotAllowed,
            GameStatus::Started->value => GameStatus::Finished,
            GameStatus::Finished->value => GameStatus::Finished,
            GameStatus::Aborted->value => ErrorCode::GameFinishNotAllowed,
        ],
        self::ACTION_ABORT => [
            GameStatus::Lobby->value => ErrorCode::GameAbortNotAllowed,
            GameStatus::Started->value => GameStatus::Aborted,
            GameStatus::Finished->value => ErrorCode::GameAbortNotAllowed,
            GameStatus::Aborted->value => GameStatus::Aborted,
        ],
        self::ACTION_REOPEN => [
            GameStatus::Lobby->value => ErrorCode::GameReopenNotAllowed,
            GameStatus::Started->value => GameStatus::Started,
            GameStatus::Finished->value => GameStatus::Started,
            GameStatus::Aborted->value => ErrorCode::GameReopenNotAllowed,
        ],
        self::ACTION_REMATCH => [
            GameStatus::Lobby->value => ErrorCode::GameNotNewest,
            GameStatus::Started->value => ErrorCode::GameNotNewest,
            GameStatus::Finished->value => GameStatus::Finished,
            GameStatus::Aborted->value => GameStatus::Aborted,
        ],
        self::ACTION_UPDATE_SETTINGS => [
            GameStatus::Lobby->value => GameStatus::Lobby,
            GameStatus::Started->value => GameStatus::Started,
            GameStatus::Finished->value => ErrorCode::GameSettingsNotEditable,
            GameStatus::Aborted->value => ErrorCode::GameSettingsNotEditable,
        ],
        self::ACTION_ADD_PLAYER => [
            GameStatus::Lobby->value => GameStatus::Lobby,
            GameStatus::Started->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Finished->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Aborted->value => ErrorCode::GameSeatsNotEditable,
        ],
        self::ACTION_REMOVE_PLAYER => [
            GameStatus::Lobby->value => GameStatus::Lobby,
            GameStatus::Started->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Finished->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Aborted->value => ErrorCode::GameSeatsNotEditable,
        ],
        self::ACTION_REORDER_SEATS => [
            GameStatus::Lobby->value => GameStatus::Lobby,
            GameStatus::Started->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Finished->value => ErrorCode::GameSeatsNotEditable,
            GameStatus::Aborted->value => ErrorCode::GameSeatsNotEditable,
        ],
    ];

    public function testMatrixCoversEveryGameStatusCaseForEveryAction(): void
    {
        $allStatuses = array_map(static fn (GameStatus $status): string => $status->value, GameStatus::cases());
        sort($allStatuses);

        foreach (self::TRANSITIONS as $action => $byStatus) {
            $covered = array_keys($byStatus);
            sort($covered);
            self::assertSame(
                $allStatuses,
                $covered,
                sprintf('Action "%s" must declare an explicit outcome for every GameStatus case.', $action),
            );
        }
    }

    /**
     * @return iterable<string, array{GameStatus, string, GameStatus|ErrorCode}>
     */
    public static function transitionProvider(): iterable
    {
        foreach (self::TRANSITIONS as $action => $byStatus) {
            foreach (GameStatus::cases() as $status) {
                $expected = $byStatus[$status->value];
                yield sprintf('%s from %s', $action, $status->value) => [$status, $action, $expected];
            }
        }
    }

    #[DataProvider('transitionProvider')]
    public function testTransitionMatrixCell(GameStatus $initialStatus, string $action, GameStatus|ErrorCode $expected): void
    {
        self::bootKernel();
        $this->authenticateAdmin();

        $includeInitialThrow = self::ACTION_UNDO === $action && in_array($initialStatus, [GameStatus::Started, GameStatus::Finished, GameStatus::Aborted], true);
        $fixture = $this->createGameFixture($initialStatus, $includeInitialThrow);
        $before = $this->snapshotGame($fixture['gameId']);

        if ($expected instanceof ErrorCode) {
            try {
                $this->executeAction($action, $fixture);
                self::fail(sprintf('Expected %s (409) for "%s" from "%s", but action succeeded.', $expected->value, $action, $initialStatus->value));
            } catch (ApiHttpException $exception) {
                self::assertSame(
                    Response::HTTP_CONFLICT,
                    $exception->getStatusCode(),
                    sprintf('Action "%s" from "%s" should fail with HTTP 409.', $action, $initialStatus->value),
                );
                self::assertSame(
                    $expected->value,
                    $exception->getErrorCode(),
                    sprintf('Action "%s" from "%s" returned unexpected error code.', $action, $initialStatus->value),
                );
            }

            self::assertSame(
                $before,
                $this->snapshotGame($fixture['gameId']),
                sprintf('Rejected action "%s" from "%s" mutated persisted game state.', $action, $initialStatus->value),
            );

            return;
        }

        $this->executeAction($action, $fixture);
        $after = $this->snapshotGame($fixture['gameId']);

        self::assertSame(
            $expected->value,
            $after['game']['status'],
            sprintf('Allowed action "%s" from "%s" should leave game in "%s".', $action, $initialStatus->value, $expected->value),
        );
        $this->assertAllowedActionEffect($action, $before, $after, $fixture);
    }

    /**
     * Verifies that same-status allowed actions actually applied their domain mutation
     * instead of silently acting as a no-op.
     *
     * @param array{game: array<string, mixed>, seats: list<array<string, mixed>>, rounds: list<array<string, mixed>>, throws: list<array<string, mixed>>} $before
     * @param array{game: array<string, mixed>, seats: list<array<string, mixed>>, rounds: list<array<string, mixed>>, throws: list<array<string, mixed>>} $after
     * @param array{gameId: int, firstPlayerId: int, secondPlayerId: int, extraPlayerId: int}                                                              $fixture
     */
    private function assertAllowedActionEffect(string $action, array $before, array $after, array $fixture): void
    {
        switch ($action) {
            case self::ACTION_THROW:
                self::assertCount(count($before['throws']) + 1, $after['throws']);

                return;

            case self::ACTION_UNDO:
                self::assertCount(count($before['throws']) - 1, $after['throws']);

                return;

            case self::ACTION_UPDATE_SETTINGS:
                self::assertSame(OutRule::Double->value, $after['game']['out_rule']);

                return;

            case self::ACTION_ADD_PLAYER:
                self::assertCount(count($before['seats']) + 1, $after['seats']);
                self::assertContains($fixture['extraPlayerId'], array_column($after['seats'], 'player_id'));

                return;

            case self::ACTION_REMOVE_PLAYER:
                self::assertCount(count($before['seats']) - 1, $after['seats']);
                self::assertNotContains($fixture['secondPlayerId'], array_column($after['seats'], 'player_id'));

                return;

            case self::ACTION_REORDER_SEATS:
                $positionsByPlayer = [];
                foreach ($after['seats'] as $seat) {
                    $playerId = is_numeric($seat['player_id']) ? (int) $seat['player_id'] : 0;
                    $positionsByPlayer[$playerId] = is_numeric($seat['position']) ? (int) $seat['position'] : null;
                }
                self::assertSame([
                    $fixture['firstPlayerId'] => 2,
                    $fixture['secondPlayerId'] => 1,
                ], $positionsByPlayer);

                return;

            default:
                return;
        }
    }

    /**
     * @param array{gameId: int, firstPlayerId: int, secondPlayerId: int, extraPlayerId: int} $fixture
     */
    private function executeAction(string $action, array $fixture): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $game = $entityManager->find(Game::class, $fixture['gameId']);
        self::assertInstanceOf(Game::class, $game);

        switch ($action) {
            case self::ACTION_START:
                $container->get(GameStartServiceInterface::class)->start($game, new StartGameRequest());

                return;

            case self::ACTION_THROW:
                $dto = $container->get(SerializerInterface::class)->deserialize(
                    json_encode(['playerId' => $fixture['firstPlayerId'], 'value' => 20], JSON_THROW_ON_ERROR),
                    ThrowRequest::class,
                    'json',
                );
                $container->get(GameThrowServiceInterface::class)->recordThrowAck(
                    $fixture['gameId'],
                    $dto,
                    $container->get(GameStateReaderInterface::class),
                );

                return;

            case self::ACTION_UNDO:
                $container->get(GameThrowServiceInterface::class)->undoThrowAck(
                    $game,
                    $container->get(GameStateReaderInterface::class),
                );

                return;

            case self::ACTION_FINISH:
                $container->get(GameFinishServiceInterface::class)->finishGame($game);

                return;

            case self::ACTION_ABORT:
                $container->get(GameAbortServiceInterface::class)->abortGame($game);

                return;

            case self::ACTION_REOPEN:
                $container->get(GameReopenServiceInterface::class)->reopen($game);

                return;

            case self::ACTION_REMATCH:
                $rematch = $container->get(RematchServiceInterface::class)->createRematch($fixture['gameId']);
                self::assertGreaterThan($fixture['gameId'], $rematch->gameId);

                return;

            case self::ACTION_UPDATE_SETTINGS:
                $container->get(GameSettingsServiceInterface::class)->updateSettings($game, new GameSettingsRequest(doubleOut: true));

                return;

            case self::ACTION_ADD_PLAYER:
                $container->get(PlayerManagementServiceInterface::class)->addPlayer($fixture['gameId'], $fixture['extraPlayerId']);

                return;

            case self::ACTION_REMOVE_PLAYER:
                $container->get(PlayerManagementServiceInterface::class)->removePlayer($fixture['gameId'], $fixture['secondPlayerId']);

                return;

            case self::ACTION_REORDER_SEATS:
                $container->get(PlayerManagementServiceInterface::class)->updatePlayerPositions($fixture['gameId'], [
                    ['playerId' => $fixture['firstPlayerId'], 'position' => 2],
                    ['playerId' => $fixture['secondPlayerId'], 'position' => 1],
                ]);

                return;

            default:
                throw new LogicException(sprintf('Unknown action "%s".', $action));
        }
    }

    /**
     * @return array{gameId: int, firstPlayerId: int, secondPlayerId: int, extraPlayerId: int}
     */
    private function createGameFixture(GameStatus $status, bool $includeInitialThrow): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $first = TestUserFactory::create($entityManager, self::USER_PREFIX, 'p1', ['ROLE_PLAYER']);
        $second = TestUserFactory::create($entityManager, self::USER_PREFIX, 'p2', ['ROLE_PLAYER']);
        $extra = TestUserFactory::create($entityManager, self::USER_PREFIX, 'p3', ['ROLE_PLAYER']);

        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStartScore(301)
            ->setOutRule(OutRule::Single)
            ->setStatus($status)
            ->setRound(GameStatus::Lobby === $status ? null : 1);

        if (GameStatus::Finished === $status) {
            $game->setFinishedAt(new DateTimeImmutable('2026-01-01 12:00:00'));
            $game->setWinner($first);
        }

        $entityManager->persist($game);

        $firstSeat = TestSeatFactory::create($first)
            ->setPosition(1)
            ->setScore($includeInitialThrow ? 281 : 301)
            ->setPlacement(GameStatus::Finished === $status ? 1 : null)
            ->setIsWinner(GameStatus::Finished === $status);
        $game->addGamePlayer($firstSeat);
        $entityManager->persist($firstSeat);

        $secondSeat = TestSeatFactory::create($second)
            ->setPosition(2)
            ->setScore(301)
            ->setPlacement(GameStatus::Finished === $status ? 2 : null)
            ->setIsWinner(false);
        $game->addGamePlayer($secondSeat);
        $entityManager->persist($secondSeat);

        if (GameStatus::Lobby !== $status) {
            $round = new Round()
                ->setRoundNumber(1)
                ->setStartedAt(new DateTime('2026-01-01 11:55:00'));
            if (GameStatus::Finished === $status) {
                $round->setFinishedAt(new DateTime('2026-01-01 12:00:00'));
            }
            $game->addRound($round);
            $entityManager->persist($round);

            if ($includeInitialThrow) {
                $throw = new RoundThrows()
                    ->setGame($game)
                    ->setRound($round)
                    ->setPlayer($first)
                    ->setThrowNumber(1)
                    ->setValue(20)
                    ->setScore(281)
                    ->setIsDouble(false)
                    ->setIsTriple(false)
                    ->setIsBust(false)
                    ->setTimestamp(new DateTime('2026-01-01 11:56:00'));
                $round->getRoundThrows()->add($throw);
                $entityManager->persist($throw);
            }
        }

        $entityManager->flush();

        $gameId = $game->getGameId();
        $firstId = $first->getId();
        $secondId = $second->getId();
        $extraId = $extra->getId();
        self::assertNotNull($gameId);
        self::assertNotNull($firstId);
        self::assertNotNull($secondId);
        self::assertNotNull($extraId);

        $entityManager->clear();

        return [
            'gameId' => $gameId,
            'firstPlayerId' => $firstId,
            'secondPlayerId' => $secondId,
            'extraPlayerId' => $extraId,
        ];
    }

    /**
     * Captures the persisted rows for the game so a rejected transition that leaks any
     * write fails the assertion immediately.
     *
     * @return array{
     *     game: array<string, mixed>,
     *     seats: list<array<string, mixed>>,
     *     rounds: list<array<string, mixed>>,
     *     throws: list<array<string, mixed>>
     * }
     */
    private function snapshotGame(int $gameId): array
    {
        $connection = self::getContainer()->get(Connection::class);

        $gameRow = $connection->fetchAssociative(
            'SELECT game_id, status, round, start_score, out_rule, finished_at, winner_id FROM game WHERE game_id = ?',
            [$gameId],
        );
        self::assertIsArray($gameRow);

        $seats = $connection->fetchAllAssociative(
            'SELECT player_id, position, score, placement, is_winner FROM game_players WHERE game_id = ? ORDER BY player_id',
            [$gameId],
        );

        $rounds = $connection->fetchAllAssociative(
            'SELECT round_number, finished_at FROM `round` WHERE game_id = ? ORDER BY round_number',
            [$gameId],
        );

        $throws = $connection->fetchAllAssociative(
            'SELECT throw_id, round_id, player_id, throw_number, value, score, is_double, is_triple, is_bust FROM round_throws WHERE game_id = ? ORDER BY throw_id',
            [$gameId],
        );

        return [
            'game' => $gameRow,
            'seats' => $seats,
            'rounds' => $rounds,
            'throws' => $throws,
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
