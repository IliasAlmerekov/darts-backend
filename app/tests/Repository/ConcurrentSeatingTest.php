<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Controller\GameThrowController;
use App\Dto\GameSettingsRequest;
use App\Dto\StartGameRequest;
use App\Dto\ThrowAckDto;
use App\Dto\ThrowRequest;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Entity\RoundThrows;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Exception\Game\GameNotNewestException;
use App\Exception\Game\GameStartNotAllowedException;
use App\Exception\Game\GameThrowNotAllowedException;
use App\Exception\Game\SeatsNotEditableException;
use App\Exception\Game\SettingsNotEditableException;
use App\Repository\GamePlayersRepository;
use App\Repository\GameRepository;
use App\Repository\InvitationRepository;
use App\Repository\PlayerStatisticsRepository;
use App\Repository\RoundRepository;
use App\Repository\RoundThrowsRepository;
use App\Repository\UserRepositoryInterface;
use App\Service\Game\FinishedGameTransition;
use App\Service\Game\GameAbortService;
use App\Service\Game\GameFinishService;
use App\Service\Game\GameSettingsService;
use App\Service\Game\GameStartService;
use App\Service\Game\GameStateReader;
use App\Service\Game\GameStateReaderInterface;
use App\Service\Game\GameStateVersionService;
use App\Service\Game\GameThrowService;
use App\Service\Game\LockedGameTransaction;
use App\Service\Game\OpenLobbyService;
use App\Service\Game\RematchService;
use App\Service\Game\UndoThrowService;
use App\Service\Invitation\InvitationService;
use App\Service\Invitation\InvitationServiceInterface;
use App\Service\Persistence\RetryingTransaction;
use App\Service\Player\GuestPlayerService;
use App\Service\Player\PlayerManagementService;
use App\Service\Security\GameAccessServiceInterface;
use App\Tests\Support\ScratchDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

/**
 * Seats, invitations and started games committed by another request after this request's
 * snapshot must still count.
 *
 * Two real connections to a scratch database: "request" runs the code under test inside a
 * transaction whose REPEATABLE READ snapshot is already taken, "other" commits a row in
 * between. A plain read in "request" would miss that row and insert a second one.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConcurrentSeatingTest extends KernelTestCase
{
    private ScratchDatabase $database;
    private Connection $request;
    private Connection $other;
    private EntityManagerInterface $entityManager;
    private GamePlayersRepository $gamePlayersRepository;

    protected function setUp(): void
    {
        self::bootKernel();

        /** @var Connection $testConnection */
        $testConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $this->database = new ScratchDatabase($testConnection, 'concurrent_seating', $projectDir);
        $this->database->migrate();
        $this->request = $this->database->connect();
        $this->other = $this->database->connect();

        $testEntityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = new EntityManager($this->request, $testEntityManager->getConfiguration());
        $this->gamePlayersRepository = new GamePlayersRepository($this->registry());
    }

    protected function tearDown(): void
    {
        $this->entityManager->close();
        $this->database->drop();
        parent::tearDown();
    }

    public function testAppendMissingPlayersCountsSeatsCommittedAfterTheSnapshot(): void
    {
        $bob = $this->insertUser('bob');
        $vanya = $this->insertUser('vanya');
        $finished = $this->insertGame('finished');
        $lobby = $this->insertGame('lobby');
        $this->insertSeat($finished, $bob, 1);
        $this->insertSeat($finished, $vanya, 2);
        $service = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class));

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // Another rematch into the same lobby seats Bob and commits.
        $this->insertSeat($lobby, $bob, 1);
        $service->appendMissingPlayers($finished, $lobby);
        $this->request->commit();

        self::assertSame(
            [[$bob, 1], [$vanya, 2]],
            $this->other->fetchAllNumeric('SELECT player_id, position FROM game_players WHERE game_id = ? ORDER BY position, game_player_id', [$lobby]),
        );
    }

    public function testJoinGivesTheNextPositionAfterASeatCommittedWhileItWaitedForTheLock(): void
    {
        $bob = $this->insertUser('bob');
        $anna = $this->insertUser('anna');
        $lobby = $this->insertGame('lobby');
        $service = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class));

        // The join's query order: the route's find() takes the snapshot, then addPlayer's locking reload.
        $this->request->beginTransaction();
        $game = $this->entityManager->find(Game::class, $lobby);
        self::assertInstanceOf(Game::class, $game);
        // Bob's join holds the game lock, adds his seat and commits first.
        $this->other->beginTransaction();
        $this->other->fetchOne('SELECT game_id FROM game WHERE game_id = ? FOR UPDATE', [$lobby]);
        $this->insertSeat($lobby, $bob, 1);
        $this->other->commit();
        $service->addPlayer($lobby, $anna);
        $this->request->commit();

        self::assertSame(
            [[$bob, 1], [$anna, 2]],
            $this->other->fetchAllNumeric('SELECT player_id, position FROM game_players WHERE game_id = ? ORDER BY position, game_player_id', [$lobby]),
        );
    }

    public function testJoinKeepsTheSeatARematchCommittedAfterTheSnapshot(): void
    {
        $anna = $this->insertUser('anna');
        $lobby = $this->insertGame('lobby');
        $service = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class));

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // A rematch seats Anna and commits while her join waits for the lobby lock.
        $this->insertSeat($lobby, $anna, 1);
        $service->addPlayer($lobby, $anna);
        $this->request->commit();

        self::assertSame(
            [[$anna, 1]],
            $this->other->fetchAllNumeric('SELECT player_id, position FROM game_players WHERE game_id = ? ORDER BY position, game_player_id', [$lobby]),
        );
    }

    public function testGuestGetsTheNextPositionAfterASeatCommittedAfterTheSnapshot(): void
    {
        $bob = $this->insertUser('bob');
        $lobby = $this->insertGame('lobby');

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // Bob's seat is committed after the snapshot, before the guest's position is looked up.
        $this->insertSeat($lobby, $bob, 1);
        $guest = $this->addGuest($lobby, 'Alex');
        $this->request->commit();

        self::assertSame(2, $guest['position']);
        self::assertSame(
            [[$bob, 1], [$guest['playerId'], 2]],
            $this->other->fetchAllNumeric('SELECT player_id, position FROM game_players WHERE game_id = ? ORDER BY position, game_player_id', [$lobby]),
        );
    }

    public function testGuestWaitsForTheGameLock(): void
    {
        $lobby = $this->insertGame('lobby');

        // Another request holds a lock on the game and has not committed.
        $this->other->beginTransaction();
        $this->other->fetchOne('SELECT game_id FROM game WHERE game_id = ? FOR SHARE', [$lobby]);

        $this->request->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->addGuest($lobby, 'Alex');
            self::fail('The guest was added without the game lock.');
        } catch (LockWaitTimeoutException) {
        }
        $this->other->commit();

        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM game_players WHERE game_id = ?', [$lobby]));
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM user WHERE is_guest = 1'));
    }

    public function testFindOneByGameIdForShareSeesAnInvitationCommittedAfterTheSnapshot(): void
    {
        $lobby = $this->insertGame('lobby');
        $invitationRepository = new InvitationRepository($this->registry());

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // Another rematch into the same lobby creates its invitation and commits.
        $this->other->insert('invitation', ['uuid' => '0192f0c4-7d3e-7a6b-9c1d-2e3f4a5b6c7d', 'game_id' => $lobby]);
        $invitation = $invitationRepository->findOneByGameIdForShare($lobby);
        $this->request->commit();

        self::assertSame($lobby, $invitation?->getGameId());
    }

    public function testRematchReusesInvitationCommittedAfterSnapshot(): void
    {
        $lobby = $this->insertGame('lobby');
        $finished = $this->insertGame('finished');
        $gameRepository = new GameRepository($this->registry());
        $players = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, $gameRepository, self::createStub(UserRepositoryInterface::class));
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());
        $invitations = new InvitationService(
            new InvitationRepository($this->registry()),
            $this->gamePlayersRepository,
            $players,
            $this->entityManager,
            self::createStub(RouterInterface::class),
            $access,
        );
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->with('join_invitation', ['uuid' => '0192f0c4-7d3e-7a6b-9c1d-2e3f4a5b6c7d'])->willReturn('/api/invite/join/existing');
        $service = new RematchService($players, $invitations, $this->entityManager, $urls, new OpenLobbyService($gameRepository, $this->entityManager), $gameRepository, $this->lockedGameTransaction($access));

        $this->request->beginTransaction();
        $this->takeSnapshot();
        $this->other->insert('invitation', ['uuid' => '0192f0c4-7d3e-7a6b-9c1d-2e3f4a5b6c7d', 'game_id' => $lobby]);
        $result = $service->createRematch($finished);
        $this->request->commit();

        self::assertSame($lobby, $result->gameId);
        self::assertSame('/api/invite/join/existing', $result->invitationLink);
        self::assertSame(1, $this->fetchInt('SELECT COUNT(*) FROM invitation WHERE game_id = ?', [$lobby]));
    }

    public function testFindOneByGameIdWithSeatsForUpdateSeesTheGameAndSeatsCommittedAfterTheSnapshot(): void
    {
        $bob = $this->insertUser('bob');
        $anna = $this->insertUser('anna');
        $lobby = $this->insertGame('lobby');
        $this->insertSeat($lobby, $bob, 1);
        $gameRepository = new GameRepository($this->registry());

        $this->request->beginTransaction();
        $game = $this->entityManager->find(Game::class, $lobby);
        self::assertInstanceOf(Game::class, $game);
        self::assertCount(1, $game->getGamePlayers());
        // A room create changes the settings and a join adds Anna, both committed while this
        // request waits for the lock.
        $this->other->update('game', ['start_score' => 501], ['game_id' => $lobby]);
        $this->insertSeat($lobby, $anna, 2);
        self::assertSame($game, $gameRepository->findOneByGameIdWithSeatsForUpdate($lobby));
        $this->request->commit();

        self::assertSame(501, $game->getStartScore());
        self::assertCount(2, $game->getGamePlayers());
    }

    public function testRematchRejectsAGameReopenedAfterTheSnapshot(): void
    {
        $finished = $this->insertGame('finished');
        $gameRepository = new GameRepository($this->registry());
        $playerManagementService = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class));
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());
        $openLobbyService = new OpenLobbyService($gameRepository, $this->entityManager);
        $service = new RematchService(
            $playerManagementService,
            self::createStub(InvitationServiceInterface::class),
            $this->entityManager,
            self::createStub(UrlGeneratorInterface::class),
            $openLobbyService,
            $gameRepository,
            $this->lockedGameTransaction($access),
        );

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // A reopen of the finished game commits while the rematch waits for the game's lock.
        $this->other->update('game', ['status' => 'started'], ['game_id' => $finished]);
        $thrown = null;
        try {
            $service->createRematch($finished);
        } catch (Throwable $exception) {
            $thrown = $exception;
            $this->request->rollBack();
        }
        self::assertInstanceOf(GameNotNewestException::class, $thrown, 'The rematch used the status from before the reopen.');

        // The reopened game keeps playing, and no lobby was opened.
        self::assertSame(
            [[$finished, 'started']],
            $this->other->fetchAllNumeric('SELECT game_id, status FROM game ORDER BY game_id'),
        );
    }

    public function testAbortStartedGamesAbortsAGameStartedAfterTheSnapshot(): void
    {
        $abandoned = $this->insertGame('started');
        $finished = $this->insertGame('finished');
        $lobby = $this->insertGame('lobby');
        $gameRepository = new GameRepository($this->registry());

        $this->request->beginTransaction();
        $this->takeSnapshot();
        // Another request starts a game and commits while this one runs.
        $startedLater = $this->insertGame('started');
        $gameRepository->abortStartedGames($lobby);
        $this->request->commit();

        self::assertSame(
            [[$abandoned, 'aborted'], [$finished, 'finished'], [$lobby, 'lobby'], [$startedLater, 'aborted']],
            $this->other->fetchAllNumeric('SELECT game_id, status FROM game ORDER BY game_id'),
        );
    }

    public function testAbortStartedGamesWaitsForAParallelStartAndAbortsItOnRetry(): void
    {
        $first = $this->insertGame('lobby');
        $second = $this->insertGame('finished');
        $gameRepository = new GameRepository($this->registry());

        // Another request aborts the started games, starts the first game and has not committed.
        $this->other->beginTransaction();
        $this->other->executeStatement("UPDATE game SET status = 'aborted' WHERE status = 'started' AND game_id <> ?", [$first]);
        $this->other->update('game', ['status' => 'started'], ['game_id' => $first]);

        // This request reopens the second game in parallel, so its bulk update has to wait.
        $this->request->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->request->beginTransaction();
        try {
            $gameRepository->abortStartedGames($second);
            self::fail('The bulk update did not wait for the parallel start.');
        } catch (LockWaitTimeoutException) {
            $this->request->rollBack();
        }
        $this->other->commit();

        // RetryingTransaction runs the request again, which now aborts the committed game.
        $this->request->beginTransaction();
        $gameRepository->abortStartedGames($second);
        $this->request->update('game', ['status' => 'started'], ['game_id' => $second]);
        $this->request->commit();

        self::assertSame(
            [[$first, 'aborted'], [$second, 'started']],
            $this->other->fetchAllNumeric('SELECT game_id, status FROM game ORDER BY game_id'),
        );
    }

    public function testFindHighestGameIdBlocksANewGameUntilCommit(): void
    {
        $finished = $this->insertGame('finished');
        $gameRepository = new GameRepository($this->registry());

        // The newest-game guard read the highest id and has not committed.
        $this->request->beginTransaction();
        self::assertSame($finished, $gameRepository->findHighestGameId());

        // A "Back to start" in parallel has to wait, or the guard's answer is stale at commit.
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->insertGame('lobby');
            self::fail('A new game was inserted while the guard held the highest id.');
        } catch (LockWaitTimeoutException) {
        }
        $this->request->commit();

        self::assertSame(
            [[$finished, 'finished']],
            $this->other->fetchAllNumeric('SELECT game_id, status FROM game ORDER BY game_id'),
        );
    }

    public function testRecordThrowRejectsAGameWonAfterItWasLoaded(): void
    {
        [$game, , $bob] = $this->startGameWithOneThrow();
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        // The winning throw commits after this request loaded the game.
        $this->commitWinningThrow($game, $bob);
        $throw = new ThrowRequest();
        $throw->playerId = $bob;
        $throw->value = 20;

        try {
            $this->throwService()->recordThrowAck($game, $throw, $this->realReader());
            self::fail('The throw used the status from before the winning throw.');
        } catch (GameThrowNotAllowedException) {
        }

        self::assertSame(2, $this->fetchInt('SELECT COUNT(*) FROM round_throws WHERE game_id = ?', [$game]));
    }

    public function testThrowAcknowledgementExcludesAConcurrentGameChange(): void
    {
        [$gameId, , $bob] = $this->startGameWithOneThrow();
        $request = new ThrowRequest();
        $request->playerId = $bob;
        $request->value = 5;
        $reader = $this->readerWithConcurrentChange($gameId, $bob);

        $ack = new GameThrowController()->throwDelta($gameId, $this->throwService(), $reader, $request, new Request());

        self::assertSame(15, $ack->scoreboardDelta->changedPlayers[0]->score);
        self::assertSame(15, $ack->throw?->score);
    }

    public function testUndoAcknowledgementExcludesAConcurrentGameChange(): void
    {
        [$gameId, , $bob] = $this->startGameWithOneThrow();
        $game = $this->entityManager->find(Game::class, $gameId);
        self::assertInstanceOf(Game::class, $game);
        $reader = $this->readerWithConcurrentChange($gameId, $bob);

        $ack = new GameThrowController()->undoThrowDelta($game, $this->throwService(), $reader, new Request());

        self::assertSame(301, $ack->scoreboardDelta->changedPlayers[0]->score);
        self::assertSame(20, $ack->undoneThrow?->score);
    }

    private function realReader(): GameStateReader
    {
        $throws = new RoundThrowsRepository($this->registry());

        return new GameStateReader($this->gamePlayersRepository, $throws, new GameStateVersionService($throws));
    }

    private function readerWithConcurrentChange(int $gameId, int $playerId): GameStateReaderInterface
    {
        $real = $this->realReader();
        $reader = $this->createMock(GameStateReaderInterface::class);
        $change = function () use ($gameId, $playerId): void {
            $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $this->other->beginTransaction();
                $this->other->fetchOne('SELECT game_id FROM game WHERE game_id = ? FOR UPDATE', [$gameId]);
                $this->other->update('game_players', ['score' => 123], ['game_id' => $gameId, 'player_id' => $playerId]);
                $this->other->commit();
            } catch (LockWaitTimeoutException) {
                $this->other->rollBack();
            }
        };
        $reader->method('buildThrowAck')->willReturnCallback(function (Game $game, ?RoundThrows $throw) use ($real, $change): ThrowAckDto {
            $change();

            return $real->buildThrowAck($game, $throw);
        });
        $reader->method('buildUndoAck')->willReturnCallback(function (Game $game, ?RoundThrows $throw) use ($real, $change): UndoAckDto {
            $change();

            return $real->buildUndoAck($game, $throw);
        });

        return $reader;
    }

    public function testUndoReopensAGameWonAfterItWasLoaded(): void
    {
        [$game, $firstThrow, $bob] = $this->startGameWithOneThrow();
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        self::assertCount(1, $loaded->getGamePlayers());
        // The winning throw commits after this request loaded the game.
        $this->commitWinningThrow($game, $bob);

        $this->throwService()->undoThrowAck($loaded, $this->realReader());

        self::assertSame(
            [['started', null, null]],
            $this->other->fetchAllNumeric('SELECT status, winner_id, finished_at FROM game WHERE game_id = ?', [$game]),
        );
        self::assertSame([[20, 0]], $this->other->fetchAllNumeric('SELECT score, is_winner FROM game_players WHERE game_id = ?', [$game]));
        self::assertSame([$firstThrow], $this->other->fetchFirstColumn('SELECT throw_id FROM round_throws WHERE game_id = ?', [$game]));
    }

    public function testUndoRejectsAGameWonAfterItWasLoadedWhenANewerGameExists(): void
    {
        [$game, , $bob] = $this->startGameWithOneThrow();
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        self::assertCount(1, $loaded->getGamePlayers());
        // The winning throw and a "Back to start" commit after this request loaded the game.
        $this->commitWinningThrow($game, $bob);
        $lobby = $this->insertGame('lobby');

        try {
            $this->throwService()->undoThrowAck($loaded, $this->realReader());
            self::fail('The undo used the status from before the winning throw.');
        } catch (GameNotNewestException) {
        }

        // The won game keeps its winner and its winning throw.
        self::assertSame(
            [[$game, 'finished', $bob], [$lobby, 'lobby', null]],
            $this->other->fetchAllNumeric('SELECT game_id, status, winner_id FROM game ORDER BY game_id'),
        );
        self::assertSame(2, $this->fetchInt('SELECT COUNT(*) FROM round_throws WHERE game_id = ?', [$game]));
    }

    public function testStartRejectsAGameStartedAfterItWasLoaded(): void
    {
        $bob = $this->insertUser('bob');
        $anna = $this->insertUser('anna');
        $lobby = $this->insertGame('lobby');
        $this->insertSeat($lobby, $bob, 1);
        $this->insertSeat($lobby, $anna, 2);
        $gameRepository = new GameRepository($this->registry());
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());
        $service = new GameStartService(
            $this->entityManager,
            new RoundRepository($this->registry()),
            $gameRepository,
            $this->lockedGameTransaction($access),
        );

        $this->request->beginTransaction();
        $loaded = $this->entityManager->find(Game::class, $lobby);
        self::assertInstanceOf(Game::class, $loaded);
        // A parallel start of the same lobby commits after this request loaded the game.
        $this->other->update('game', ['status' => 'started', 'round' => 1], ['game_id' => $lobby]);
        $this->other->insert('round', ['game_id' => $lobby, 'round_number' => 1]);
        try {
            $service->start($loaded, new StartGameRequest());
            self::fail('The start used the status from before the parallel start.');
        } catch (GameStartNotAllowedException) {
            // start() threw before it wrote anything, so commit and rollback end the same.
            $this->request->commit();
        }

        // The parallel start keeps its game and its one first round.
        self::assertSame(
            [['started', 1]],
            $this->other->fetchAllNumeric('SELECT status, round FROM game WHERE game_id = ?', [$lobby]),
        );
        self::assertSame(1, $this->fetchInt('SELECT COUNT(*) FROM round WHERE game_id = ? AND round_number = 1', [$lobby]));
    }

    public function testAbortStartedGamesKeepsTheExceptedGameStarted(): void
    {
        $other = $this->insertGame('started');
        $kept = $this->insertGame('started');

        new GameRepository($this->registry())->abortStartedGames($kept);

        self::assertSame(
            [[$other, 'aborted'], [$kept, 'started']],
            $this->other->fetchAllNumeric('SELECT game_id, status FROM game ORDER BY game_id'),
        );
    }

    public function testFinishRanksTheScoresCommittedAfterTheGameWasLoaded(): void
    {
        $bob = $this->insertUser('bob');
        $anna = $this->insertUser('anna');
        $game = $this->insertGame('started');
        $this->insertSeat($game, $bob, 1);
        $this->insertSeat($game, $anna, 2);
        $this->other->update('game_players', ['score' => 20], ['game_id' => $game, 'player_id' => $bob]);
        $this->other->update('game_players', ['score' => 50], ['game_id' => $game, 'player_id' => $anna]);
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        self::assertCount(2, $loaded->getGamePlayers());
        // Anna's checkout commits after this request loaded the game and its seats.
        $this->other->update('game_players', ['score' => 0], ['game_id' => $game, 'player_id' => $anna]);

        $this->finishService()->finishGame($loaded);

        self::assertSame(
            [[$anna, 1, 1], [$bob, 2, 0]],
            $this->other->fetchAllNumeric('SELECT player_id, placement, is_winner FROM game_players WHERE game_id = ? ORDER BY placement', [$game]),
        );
        self::assertSame(
            [['finished', $anna]],
            $this->other->fetchAllNumeric('SELECT status, winner_id FROM game WHERE game_id = ?', [$game]),
        );
    }

    public function testUpdateSettingsRejectsAGameFinishedAfterItWasLoaded(): void
    {
        $game = $this->insertGame('lobby');
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        // The game finishes after the settings request loaded it.
        $this->other->update('game', ['status' => 'finished'], ['game_id' => $game]);
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());

        try {
            new GameSettingsService($this->entityManager, new RoundThrowsRepository($this->registry()), $this->lockedGameTransaction($access))
                ->updateSettings($loaded, new GameSettingsRequest(startScore: 501));
            self::fail('The settings changed a finished game.');
        } catch (SettingsNotEditableException) {
        }

        self::assertSame(
            [['finished', 301]],
            $this->other->fetchAllNumeric('SELECT status, start_score FROM game WHERE game_id = ?', [$game]),
        );
    }

    public function testGuestRejectsAGameStartedAfterItWasLoaded(): void
    {
        $bob = $this->insertUser('bob');
        $game = $this->insertGame('lobby');
        $this->insertSeat($game, $bob, 1);
        // The service gets only the ID. This load puts a lobby Game in the identity map, so the
        // test checks that the locking read sees the started status past that stale entity.
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        // The game starts after the guest request loaded it.
        $this->other->update('game', ['status' => 'started'], ['game_id' => $game]);
        $gameRepository = new GameRepository($this->registry());
        $service = new GuestPlayerService(
            $this->gamePlayersRepository,
            new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, $gameRepository, self::createStub(UserRepositoryInterface::class)),
        );

        $thrown = null;
        try {
            $service->createGuestPlayer($game, 'Alex');
        } catch (Throwable $exception) {
            $thrown = $exception;
        }
        self::assertInstanceOf(SeatsNotEditableException::class, $thrown, 'A guest was seated in a started game.');

        self::assertSame([[$bob]], $this->other->fetchAllNumeric('SELECT player_id FROM game_players WHERE game_id = ?', [$game]));
    }

    public function testReorderRejectsAGameStartedAfterItWasLoaded(): void
    {
        $bob = $this->insertUser('bob');
        $vanya = $this->insertUser('vanya');
        $game = $this->insertGame('lobby');
        $this->insertSeat($game, $bob, 1);
        $this->insertSeat($game, $vanya, 2);
        // The room controller loads the game before it calls the service.
        self::assertInstanceOf(Game::class, $this->entityManager->find(Game::class, $game));
        // The game starts after the reorder request loaded it.
        $this->other->update('game', ['status' => 'started'], ['game_id' => $game]);
        $service = new PlayerManagementService($this->gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class));

        try {
            $service->updatePlayerPositions($game, [['playerId' => $bob, 'position' => 2], ['playerId' => $vanya, 'position' => 1]]);
            self::fail('A started game was reordered.');
        } catch (SeatsNotEditableException) {
        }

        self::assertSame(
            [[$bob, 1], [$vanya, 2]],
            $this->other->fetchAllNumeric('SELECT player_id, position FROM game_players WHERE game_id = ? ORDER BY position', [$game]),
        );
    }

    public function testAbortWaitsForTheGameLock(): void
    {
        // An aborted game makes a lock-free abort a no-op write, so only the lock read can make it wait.
        $game = $this->insertGame('aborted');
        $loaded = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $loaded);
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());

        // A reopen holds the game lock and has not committed.
        $this->other->beginTransaction();
        $this->other->update('game', ['status' => 'started'], ['game_id' => $game]);
        $this->request->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            new GameAbortService($this->lockedGameTransaction($access))->abortGame($loaded);
            self::fail('The abort did not wait for the game lock.');
        } catch (LockWaitTimeoutException) {
        }

        // The timeout closed the request's entity manager, as in production before a retry.
        // A single process cannot block inside the abort until the commit, so the wait is shown by
        // the timeout above and the order by the abort below, which acts on the holder's commit.
        $this->entityManager = new EntityManager($this->request, $this->entityManager->getConfiguration());
        $stale = $this->entityManager->find(Game::class, $game);
        self::assertInstanceOf(Game::class, $stale);
        self::assertSame(GameStatus::Aborted, $stale->getStatus());
        $this->other->commit();

        new GameAbortService($this->lockedGameTransaction($access))->abortGame($stale);

        self::assertSame('aborted', $this->other->fetchOne('SELECT status FROM game WHERE game_id = ?', [$game]));
    }

    /**
     * Repositories built on it run their queries through the "request" connection.
     */
    private function registry(): ManagerRegistry
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);

        return $registry;
    }

    /**
     * The first consistent read fixes the transaction's REPEATABLE READ snapshot.
     */
    private function takeSnapshot(): void
    {
        $this->request->fetchOne('SELECT COUNT(*) FROM game_players');
    }

    private function insertUser(string $name): int
    {
        $this->other->insert('user', [
            'email' => $name.'@test.dev',
            'roles' => '["ROLE_PLAYER"]',
            'password' => 'unused',
            'username' => $name,
            'display_name' => $name,
        ]);

        return (int) $this->other->lastInsertId();
    }

    private function insertGame(string $status): int
    {
        $this->other->insert('game', ['date' => '2026-10-01', 'status' => $status]);

        return (int) $this->other->lastInsertId();
    }

    /**
     * Adds the guest through a new entity manager: a failed transaction closes the old one.
     *
     * @return array{playerId:int,name:string,position:int|null,isGuest:bool}
     */
    private function addGuest(int $gameId, string $name): array
    {
        $testEntityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = new EntityManager($this->request, $testEntityManager->getConfiguration());
        $gamePlayersRepository = new GamePlayersRepository($this->registry());
        $service = new GuestPlayerService(
            $gamePlayersRepository,
            new PlayerManagementService($gamePlayersRepository, $this->entityManager, new GameRepository($this->registry()), self::createStub(UserRepositoryInterface::class)),
        );

        return $service->createGuestPlayer($gameId, $name);
    }

    /**
     * @param list<mixed> $params
     */
    private function fetchInt(string $sql, array $params = []): int
    {
        $value = $this->other->fetchOne($sql, $params);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    private function throwService(): GameThrowService
    {
        $gameRepository = new GameRepository($this->registry());
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());

        return new GameThrowService(
            $this->gamePlayersRepository,
            new RoundRepository($this->registry()),
            new RoundThrowsRepository($this->registry()),
            $this->entityManager,
            $this->lockedGameTransaction($access),
            new UndoThrowService(new RoundRepository($this->registry()), new RoundThrowsRepository($this->registry()), $this->entityManager, new FinishedGameTransition($gameRepository)),
            $this->finishService(),
        );
    }

    private function finishService(): GameFinishService
    {
        $access = $this->createMock(GameAccessServiceInterface::class);
        $access->method('assertAdmin')->willReturn(new User());

        return new GameFinishService(
            $this->gamePlayersRepository,
            new PlayerStatisticsRepository($this->entityManager),
            $access,
            $this->lockedGameTransaction($access),
        );
    }

    private function lockedGameTransaction(GameAccessServiceInterface $access): LockedGameTransaction
    {
        $registry = $this->registry();

        return new LockedGameTransaction($access, $this->entityManager, new RetryingTransaction($this->entityManager, $registry), new GameRepository($registry));
    }

    /**
     * Bob is on 20 after his first throw in round 1.
     *
     * @return array{int, int, int} the game, the first throw and Bob
     */
    private function startGameWithOneThrow(): array
    {
        $bob = $this->insertUser('bob');
        $game = $this->insertGame('started');
        $this->other->update('game', ['round' => 1], ['game_id' => $game]);
        $this->insertSeat($game, $bob, 1);
        $this->other->update('game_players', ['score' => 20], ['game_id' => $game]);
        $this->other->insert('round', ['game_id' => $game, 'round_number' => 1]);

        return [$game, $this->insertThrow($game, $bob, 1, 20), $bob];
    }

    /**
     * Bob checks out from 20 and wins.
     */
    private function commitWinningThrow(int $gameId, int $bob): void
    {
        $this->insertThrow($gameId, $bob, 2, 0);
        $this->other->update('game_players', ['score' => 0, 'is_winner' => 1], ['game_id' => $gameId]);
        $this->other->update(
            'game',
            ['status' => 'finished', 'winner_id' => $bob, 'finished_at' => '2026-10-01 20:00:00'],
            ['game_id' => $gameId],
        );
    }

    private function insertThrow(int $gameId, int $playerId, int $throwNumber, int $remainingScore): int
    {
        $this->other->insert('round_throws', [
            'game_id' => $gameId,
            'round_id' => $this->other->fetchOne('SELECT round_id FROM round WHERE game_id = ?', [$gameId]),
            'player_id' => $playerId,
            'throw_number' => $throwNumber,
            'value' => 20,
            'score' => $remainingScore,
            'timestamp' => '2026-10-01 20:00:00',
        ]);

        return (int) $this->other->lastInsertId();
    }

    private function insertSeat(int $gameId, int $playerId, int $position): void
    {
        $this->other->insert('game_players', [
            'game_id' => $gameId,
            'player_id' => $playerId,
            'position' => $position,
            'display_name_snapshot' => 'player',
        ]);
    }
}
