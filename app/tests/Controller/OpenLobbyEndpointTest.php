<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * At most one game is in the lobby; room create and rematch return it (ADR 0003).
 */
final class OpenLobbyEndpointTest extends WebTestCase
{
    private const string USER_PREFIX = 'openlobby';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $admin = TestUserFactory::create($this->entityManager, self::USER_PREFIX, 'admin', ['ROLE_ADMIN']);
        $this->entityManager->flush();
        $this->client->loginUser($admin);
    }

    public function testRoomCreateWithOpenLobbyReturnsItAndAppliesOnlyTheSettings(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $anna = $this->createPlayer('anna');
        $previous = $this->createGame(GameStatus::Finished, [$anna]);
        $lobby = $this->createGame(GameStatus::Lobby, [$bob, $vanya]);
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', [
            'previousGameId' => $previous->getGameId(),
            'playerIds' => [(int) $anna->getId()],
            'excludePlayerIds' => [(int) $bob->getId()],
            'startScore' => 501,
            'doubleOut' => true,
            'tripleOut' => false,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true, 'gameId' => $lobby->getGameId()], $response);
        self::assertSame($gameCount, $this->countGames());
        $reloaded = $this->reload($lobby);
        self::assertSame(GameStatus::Lobby, $reloaded->getStatus());
        self::assertSame(501, $reloaded->getStartScore());
        self::assertTrue($reloaded->isDoubleOut());
        self::assertFalse($reloaded->isTripleOut());
        self::assertSame([$bob->getId(), $vanya->getId()], $this->seatedPlayerIds($reloaded));
    }

    public function testRoomCreateWithoutOpenLobbyCreatesOne(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $this->createGame(GameStatus::Started, [$bob]);
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', [
            'playerIds' => [(int) $bob->getId(), (int) $vanya->getId()],
            'startScore' => 501,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame($gameCount + 1, $this->countGames());
        $created = $this->entityManager->find(Game::class, $response['gameId']);
        self::assertInstanceOf(Game::class, $created);
        self::assertSame(GameStatus::Lobby, $created->getStatus());
        self::assertSame(501, $created->getStartScore());
        self::assertSame([$bob->getId(), $vanya->getId()], $this->seatedPlayerIds($created));
    }

    /**
     * A typed summary URL can point the frontend at an older game, so the server ignores
     * previousGameId and seats the requested players as they come (#133).
     */
    public function testRoomCreateIgnoresPreviousGameIdAndSeatsTheRequestedPlayers(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $anna = $this->createPlayer('anna');
        $older = $this->createGame(GameStatus::Finished, [$anna, $bob]);
        $this->createGame(GameStatus::Finished, [$vanya]);

        $response = $this->postJson('/api/room/create', [
            'previousGameId' => $older->getGameId(),
            'playerIds' => [(int) $vanya->getId(), (int) $bob->getId(), (int) $anna->getId()],
            'excludePlayerIds' => [(int) $anna->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $created = $this->entityManager->find(Game::class, $response['gameId']);
        self::assertInstanceOf(Game::class, $created);
        self::assertSame([$vanya->getId(), $bob->getId()], $this->seatedPlayerIds($created));
    }

    public function testRoomCreateWithAnUnknownPlayerIsRejectedAndOpensNoLobby(): void
    {
        $bob = $this->createPlayer('bob');
        $rawUnknownId = $this->entityManager->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000 FROM `user`');
        self::assertIsNumeric($rawUnknownId);
        $unknownId = (int) $rawUnknownId;
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', ['playerIds' => [(int) $bob->getId(), $unknownId]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('PLAYER_NOT_FOUND', $response['error'] ?? null);
        self::assertSame($gameCount, $this->countGames());
    }

    public function testRoomCreateWithOpenLobbyRejectsMorePlayersThanAGameSeatsAndKeepsTheLobby(): void
    {
        $bob = $this->createPlayer('bob');
        $lobby = $this->createGame(GameStatus::Lobby, [$bob]);
        $lobby->setStartScore(301);
        $this->entityManager->flush();
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', [
            'playerIds' => $this->createPlayerIds(Game::MAX_PARTICIPANTS + 1),
            'startScore' => 501,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('REQUEST_VALIDATION_FAILED', $response['error'] ?? null);
        self::assertSame($gameCount, $this->countGames());
        $reloaded = $this->reload($lobby);
        self::assertSame(301, $reloaded->getStartScore());
        self::assertSame([$bob->getId()], $this->seatedPlayerIds($reloaded));
    }

    public function testRoomCreateWithMorePlayersThanAGameSeatsIsRejectedAndOpensNoLobby(): void
    {
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', ['playerIds' => $this->createPlayerIds(Game::MAX_PARTICIPANTS + 1)]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('REQUEST_VALIDATION_FAILED', $response['error'] ?? null);
        self::assertSame($gameCount, $this->countGames());
    }

    public function testRoomCreateCountsTheLimitOnTheListAsSentBeforeExcludingPlayers(): void
    {
        $playerIds = $this->createPlayerIds(Game::MAX_PARTICIPANTS + 1);
        $gameCount = $this->countGames();

        $response = $this->postJson('/api/room/create', ['playerIds' => $playerIds, 'excludePlayerIds' => [$playerIds[0]]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('REQUEST_VALIDATION_FAILED', $response['error'] ?? null);
        self::assertSame($gameCount, $this->countGames());
    }

    public function testRoomCreateWithExactlyAsManyPlayersAsAGameSeatsOpensAFullLobby(): void
    {
        $playerIds = $this->createPlayerIds(Game::MAX_PARTICIPANTS);

        $response = $this->postJson('/api/room/create', ['playerIds' => $playerIds]);

        self::assertResponseIsSuccessful();
        $created = $this->entityManager->find(Game::class, $response['gameId']);
        self::assertInstanceOf(Game::class, $created);
        self::assertSame($playerIds, $this->seatedPlayerIds($created));
    }

    public function testRoomCreateWithExactlyAsManyExcludedPlayersAsAGameSeatsPassesValidation(): void
    {
        $playerIds = $this->createPlayerIds(Game::MAX_PARTICIPANTS + 1);

        $response = $this->postJson('/api/room/create', [
            'playerIds' => [$playerIds[0]],
            'excludePlayerIds' => array_slice($playerIds, 1),
        ]);

        self::assertResponseIsSuccessful();
        $created = $this->entityManager->find(Game::class, $response['gameId']);
        self::assertInstanceOf(Game::class, $created);
        self::assertSame([$playerIds[0]], $this->seatedPlayerIds($created));
    }

    public function testRematchWithOpenLobbyReturnsItWithMissingPlayersAndOldSettings(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $anna = $this->createPlayer('anna');
        $lobby = $this->createGame(GameStatus::Lobby, [$vanya, $anna]);
        $finished = $this->createGame(GameStatus::Finished, [$bob, $vanya]);
        $finished->setStartScore(501)->setOutRule(OutRule::Double);
        $this->entityManager->flush();
        $gameCount = $this->countGames();

        $response = $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertTrue($response['success']);
        self::assertSame($lobby->getGameId(), $response['gameId']);
        self::assertSame($gameCount, $this->countGames());
        $reloaded = $this->reload($lobby);
        self::assertSame(GameStatus::Lobby, $reloaded->getStatus());
        self::assertSame([$vanya->getId(), $anna->getId(), $bob->getId()], $this->seatedPlayerIds($reloaded));
        self::assertSame(501, $reloaded->getStartScore());
        self::assertTrue($reloaded->isDoubleOut());
        self::assertFalse($reloaded->isTripleOut());
    }

    /**
     * The first rematch makes the lobby the newest game, so the second one targets an older
     * game (ADR 0005).
     */
    public function testRepeatedRematchIsRejectedAndKeepsTheLobbySeats(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $anna = $this->createPlayer('anna');
        $finished = $this->createGame(GameStatus::Finished, [$bob, $vanya]);

        $first = $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));
        $lobby = $this->entityManager->find(Game::class, $first['gameId']);
        self::assertInstanceOf(Game::class, $lobby);
        $reloadedAnna = $this->entityManager->find(User::class, $anna->getId());
        self::assertInstanceOf(User::class, $reloadedAnna);
        $seat = TestSeatFactory::create($reloadedAnna)->setPosition(3);
        $lobby->addGamePlayer($seat);
        $this->entityManager->persist($seat);
        $this->entityManager->flush();
        $second = $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('GAME_NOT_NEWEST', $second['error'] ?? null);
        self::assertSame([$vanya->getId(), $bob->getId(), $anna->getId()], $this->seatedPlayerIds($this->reload($lobby)));
    }

    public function testRematchWithoutOpenLobbyCreatesOne(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $finished = $this->createGame(GameStatus::Finished, [$bob, $vanya]);
        $finished->setStartScore(501)->setOutRule(OutRule::Double);
        $this->entityManager->flush();
        $gameCount = $this->countGames();

        $response = $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($gameCount + 1, $this->countGames());
        $created = $this->entityManager->find(Game::class, $response['gameId']);
        self::assertInstanceOf(Game::class, $created);
        self::assertSame(GameStatus::Lobby, $created->getStatus());
        self::assertSame(501, $created->getStartScore());
        self::assertTrue($created->isDoubleOut());
        // Bob placed first, so he takes the last seat.
        self::assertSame([$vanya->getId(), $bob->getId()], $this->seatedPlayerIds($created));
    }

    public function testRematchThenStartWithOpenLobbyStartsThatLobbyWithEveryPlayer(): void
    {
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $anna = $this->createPlayer('anna');
        $lobby = $this->createGame(GameStatus::Lobby, [$bob, $anna]);
        $finished = $this->createGame(GameStatus::Finished, [$bob, $vanya]);
        $finished->setStartScore(501)->setOutRule(OutRule::Double);
        $this->entityManager->flush();
        $gameCount = $this->countGames();

        $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson(sprintf('/api/game/%d/start', $lobby->getGameId()));

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($gameCount, $this->countGames());
        $reloaded = $this->reload($lobby);
        self::assertSame(GameStatus::Started, $reloaded->getStatus());
        self::assertSame([$bob->getId(), $anna->getId(), $vanya->getId()], $this->seatedPlayerIds($reloaded));
        self::assertSame(501, $reloaded->getStartScore());
        self::assertTrue($reloaded->isDoubleOut());
    }

    public function testRematchStopsAddingPlayersWhenTheLobbyIsFull(): void
    {
        $lobbyPlayers = array_map(fn (int $index): User => $this->createPlayer('lobby'.$index), range(1, 9));
        $bob = $this->createPlayer('bob');
        $vanya = $this->createPlayer('vanya');
        $lobby = $this->createGame(GameStatus::Lobby, $lobbyPlayers);
        $finished = $this->createGame(GameStatus::Finished, [$bob, $vanya]);

        $this->postJson(sprintf('/api/room/%d/rematch', $finished->getGameId()));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(
            [...array_map(static fn (User $player): ?int => $player->getId(), $lobbyPlayers), $vanya->getId()],
            $this->seatedPlayerIds($this->reload($lobby)),
        );
    }

    /**
     * @return list<int>
     */
    private function createPlayerIds(int $count): array
    {
        return array_map(fn (int $index): int => (int) $this->createPlayer('seat'.$index)->getId(), range(1, $count));
    }

    private function createPlayer(string $label): User
    {
        $player = TestUserFactory::create($this->entityManager, self::USER_PREFIX, $label, ['ROLE_PLAYER']);
        $this->entityManager->flush();

        return $player;
    }

    /**
     * @param list<User> $players
     */
    private function createGame(GameStatus $status, array $players): Game
    {
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStatus($status);
        if (GameStatus::Finished === $status) {
            $game->setFinishedAt(new DateTimeImmutable());
        }
        $this->entityManager->persist($game);
        foreach ($players as $index => $player) {
            $seat = TestSeatFactory::create($player)->setPosition($index + 1);
            $game->addGamePlayer($seat);
            $this->entityManager->persist($seat);
        }
        $this->entityManager->flush();

        return $game;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function postJson(string $uri, array $payload = []): array
    {
        $this->client->request(Request::METHOD_POST, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
        $this->entityManager->clear();

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    private function countGames(): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM game');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function reload(Game $game): Game
    {
        $reloaded = $this->entityManager->find(Game::class, $game->getGameId());
        self::assertInstanceOf(Game::class, $reloaded);

        return $reloaded;
    }

    /**
     * @return list<int|null>
     */
    private function seatedPlayerIds(Game $game): array
    {
        $seats = $game->getGamePlayers()->toArray();
        usort($seats, static fn (GamePlayers $a, GamePlayers $b): int => $a->getPosition() <=> $b->getPosition());

        return array_map(static fn (GamePlayers $seat): ?int => $seat->getPlayer()?->getId(), $seats);
    }
}
