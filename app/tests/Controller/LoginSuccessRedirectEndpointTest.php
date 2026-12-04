<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\Invitation;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Tests\Support\SameOriginLogin;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Login success (GET /api/login/success and POST /api/login) for a player without a working
 * invitation: back to their current game, or the Profile when they have none (#105).
 */
final class LoginSuccessRedirectEndpointTest extends WebTestCase
{
    private const string USER_PREFIX = 'loginredirect';

    public function testPlayerWithoutCurrentGameLandsOnProfile(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $client->loginUser($player);

        $payload = $this->getLoginSuccess($client);

        self::assertSame($this->loginBody($player, '/playerprofile'), $payload);
    }

    /**
     * @return Iterator<string, array{GameStatus}>
     */
    public static function currentGameStatuses(): Iterator
    {
        yield 'lobby' => [GameStatus::Lobby];
        yield 'started' => [GameStatus::Started];
    }

    #[DataProvider('currentGameStatuses')]
    public function testPlayerWithCurrentGameReturnsToIt(GameStatus $status): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $gameId = $this->createGame($status, $player);
        $client->loginUser($player);

        $payload = $this->getLoginSuccess($client);

        self::assertSame($this->loginBody($player, '/joined', ['gameId' => $gameId]), $payload);
    }

    /**
     * @return Iterator<string, array{GameStatus}>
     */
    public static function endedGameStatuses(): Iterator
    {
        yield 'finished' => [GameStatus::Finished];
        yield 'aborted' => [GameStatus::Aborted];
    }

    #[DataProvider('endedGameStatuses')]
    public function testPlayerWhoseGamesAllEndedLandsOnProfile(GameStatus $status): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $this->createGame($status, $player);
        $client->loginUser($player);

        $payload = $this->getLoginSuccess($client);

        self::assertIsString($payload['redirect'] ?? null);
        self::assertSame('/playerprofile', parse_url($payload['redirect'], PHP_URL_PATH));
        self::assertArrayNotHasKey('gameId', $payload);
    }

    public function testPlayerRemovedFromTheRoomLandsOnProfile(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $gameId = $this->createGame(GameStatus::Lobby, $player);

        $client->loginUser($admin);
        $client->request(Request::METHOD_DELETE, sprintf('/api/room/%d?playerId=%d', $gameId, $player->getId()));
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());

        $client->loginUser($player);
        $payload = $this->getLoginSuccess($client);

        self::assertIsString($payload['redirect'] ?? null);
        self::assertSame('/playerprofile', parse_url($payload['redirect'], PHP_URL_PATH));
        self::assertArrayNotHasKey('gameId', $payload);
    }

    public function testPostLoginWithCurrentGameReturnsToIt(): void
    {
        $client = self::createClient();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $player = $this->createUser('poster', 'ROLE_PLAYER');
        $player->setPassword($hasher->hashPassword($player, 'correct-password'));
        $gameId = $this->createGame(GameStatus::Lobby, $player);

        SameOriginLogin::post($client, (string) $player->getEmail(), 'correct-password');

        $payload = $this->decodeLoginSuccess($client);
        self::assertIsString($payload['redirect'] ?? null);
        self::assertSame('/joined', parse_url($payload['redirect'], PHP_URL_PATH));
        self::assertSame($gameId, $payload['gameId']);
    }

    public function testFailedInvitationLandsOnProfileEvenWithACurrentGame(): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $this->createGame(GameStatus::Lobby, $player);
        $startedGameId = $this->createGame(GameStatus::Started, $this->createUser('other', 'ROLE_PLAYER'));
        $startedGame = $entityManager->getReference(Game::class, $startedGameId);
        self::assertInstanceOf(Game::class, $startedGame);
        $invitation = new Invitation()->setUuid(Uuid::v4())->setGame($startedGame);
        $entityManager->persist($invitation);
        $entityManager->flush();

        $client->request(Request::METHOD_GET, sprintf('/api/invite/join/%s', $invitation->getUuid()));
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $client->loginUser($player);
        $payload = $this->getLoginSuccess($client);

        self::assertIsString($payload['redirect'] ?? null);
        self::assertSame('/playerprofile', parse_url($payload['redirect'], PHP_URL_PATH));
        self::assertSame('GAME_ALREADY_STARTED', $payload['invitationError']);
        self::assertArrayNotHasKey('gameId', $payload);
    }

    public function testAdminWithoutInvitationLandsOnStart(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $client->loginUser($admin);

        $payload = $this->getLoginSuccess($client);

        self::assertSame($this->loginBody($admin, '/start'), $payload);
    }

    /**
     * The login success body, every field in response order.
     *
     * @param array<string, int|string> $extra fields after `redirect`
     *
     * @return array<string, mixed>
     */
    private function loginBody(User $user, string $frontendPath, array $extra = []): array
    {
        return [
            'success' => true,
            'roles' => $user->getStoredRoles(),
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'redirect' => 'http://localhost:5173'.$frontendPath,
            ...$extra,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getLoginSuccess(KernelBrowser $client): array
    {
        $client->request(Request::METHOD_GET, '/api/login/success');

        return $this->decodeLoginSuccess($client);
    }

    /**
     * Login success responses do not disable nginx buffering.
     *
     * @return array<string, mixed>
     */
    private function decodeLoginSuccess(KernelBrowser $client): array
    {
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $client->getResponse()->getContent());
        self::assertFalse($client->getResponse()->headers->has('X-Accel-Buffering'));

        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['success']);
        /** @var array<string, mixed> $result */
        $result = $payload;

        return $result;
    }

    private function createUser(string $label, string $role): User
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = TestUserFactory::create($entityManager, self::USER_PREFIX, $label, [$role]);
        $entityManager->flush();

        return $user;
    }

    private function createGame(GameStatus $status, User $player): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStartScore(301)
            ->setOutRule(OutRule::Single)
            ->setStatus($status);
        $entityManager->persist($game);

        $seat = TestSeatFactory::create($player)
            ->setGame($game)
            ->setPosition(1)
            ->setScore(301)
            ->setIsWinner(false);
        $game->addGamePlayer($seat);
        $entityManager->persist($seat);
        $entityManager->flush();

        $gameId = $game->getGameId();
        self::assertNotNull($gameId);

        return $gameId;
    }
}
