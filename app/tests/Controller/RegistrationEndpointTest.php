<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\Invitation;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\UserRepository;
use App\Tests\Support\SameOriginLogin;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Posts to /api/register through the real kernel, payload resolver, and validator, so a
 * constraint that throws while the payload is validated shows up as a failing status code.
 *
 * A successful registration logs the player in and answers like a login would (#81).
 */
final class RegistrationEndpointTest extends WebTestCase
{
    private const string USER_PREFIX = 'reg';
    private const string REMEMBER_COOKIE = 'REMEMBERME';

    public function testValidPayloadRegistersPlayer(): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_CREATED);

        self::assertTrue($payload['success']);
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]);
        self::assertInstanceOf(User::class, $user);
        self::assertContains('ROLE_PLAYER', $user->getRoles());
    }

    public function testRegistrationStoresTheRegistrationDateShownInTheProfile(): void
    {
        $client = self::createClient();
        $before = new DateTimeImmutable('-1 second');

        $this->postRegistration($client, $this->validBody(), Response::HTTP_CREATED);

        $client->request(Request::METHOD_GET, '/api/player/profile');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $profile = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($profile);
        self::assertIsString($profile['registeredAt']);
        $registeredAt = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $profile['registeredAt']);
        self::assertInstanceOf(DateTimeImmutable::class, $registeredAt);
        self::assertGreaterThanOrEqual($before, $registeredAt);
        self::assertLessThanOrEqual(new DateTimeImmutable('+1 second'), $registeredAt);
    }

    public function testRegistrationLogsTheNewPlayerIn(): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $this->postRegistration($client, $body, Response::HTTP_CREATED);

        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['success'], (string) $client->getResponse()->getContent());
        self::assertSame($body['email'], $payload['email']);
    }

    public function testRegistrationStartsARememberedLogin(): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $this->postRegistration($client, $body, Response::HTTP_CREATED);

        self::assertNotNull($client->getCookieJar()->get(self::REMEMBER_COOKIE));
        $tokenCount = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM rememberme_token WHERE username = :username',
            ['username' => $body['email']],
        );
        self::assertIsNumeric($tokenCount);
        self::assertSame(1, (int) $tokenCount);
    }

    public function testRegistrationWithoutInvitationAnswersLikeAPlayerLogin(): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_CREATED);

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($client->getResponse()->headers->has('X-Accel-Buffering'));
        self::assertSame([
            'success' => true,
            'roles' => ['ROLE_PLAYER'],
            'id' => $user->getId(),
            'email' => $body['email'],
            'username' => $body['username'],
            'redirect' => 'http://localhost:5173/playerprofile',
        ], $payload);
        self::assertSame($this->loginRedirect($client, $body, null), $payload['redirect']);
    }

    public function testRegistrationWithInvitationJoinsTheRoom(): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = $this->createGame($entityManager, GameStatus::Lobby);
        $gameId = (int) $game->getGameId();
        $this->scanInvitation($client, $this->createInvitation($entityManager, $game));
        $body = $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_CREATED);

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue(self::getContainer()->get(GamePlayersRepositoryInterface::class)->isPlayerInGame($gameId, (int) $user->getId()));
        self::assertFalse($client->getResponse()->headers->has('X-Accel-Buffering'));
        self::assertSame([
            'success' => true,
            'roles' => ['ROLE_PLAYER'],
            'id' => $user->getId(),
            'email' => $body['email'],
            'username' => $body['username'],
            'redirect' => 'http://localhost:5173/joined',
            'gameId' => $gameId,
        ], $payload);
        $this->assertInvitationCleared($client);
        // At most one game is in the lobby, so the first room starts before the next one opens.
        $entityManager->getConnection()->update('game', ['status' => GameStatus::Started->value], ['game_id' => $gameId]);
        $nextInvitation = $this->createInvitation($entityManager, $this->createGame($entityManager, GameStatus::Lobby));
        self::assertSame($this->loginRedirect($client, $body, $nextInvitation), $payload['redirect']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unjoinableInvitations(): iterable
    {
        yield 'game started' => ['GAME_ALREADY_STARTED'];
        yield 'join not allowed' => ['GAME_JOIN_NOT_ALLOWED'];
        yield 'room full' => ['GAME_ROOM_FULL'];
        yield 'game gone' => ['GAME_NOT_FOUND'];
    }

    #[DataProvider('unjoinableInvitations')]
    public function testRegistrationWithUnjoinableInvitationStillLogsThePlayerIn(string $errorCode): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = $this->createGame($entityManager, GameStatus::Lobby);
        $this->scanInvitation($client, $this->createInvitation($entityManager, $game));
        $this->makeUnjoinable($entityManager, $game, $errorCode);
        $body = $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_CREATED);

        self::assertInstanceOf(User::class, self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
        self::assertTrue($payload['success']);
        self::assertSame($errorCode, $payload['invitationError']);
        self::assertIsString($payload['redirect'] ?? null);
        self::assertSame('/playerprofile', parse_url($payload['redirect'], PHP_URL_PATH));
        self::assertArrayNotHasKey('gameId', $payload);
        $this->assertInvitationCleared($client);
        $this->assertLoggedInAs($client, $body['email']);
    }

    public function testInvalidRegistrationKeepsTheInvitationAndLogsNobodyIn(): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = $this->createGame($entityManager, GameStatus::Lobby);
        $invitation = $this->createInvitation($entityManager, $game);
        $this->scanInvitation($client, $invitation);
        $body = ['plainPassword' => '12345'] + $this->validBody();

        $this->postRegistration($client, $body, Response::HTTP_UNPROCESSABLE_ENTITY);

        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
        self::assertNull($client->getCookieJar()->get(self::REMEMBER_COOKIE));
        self::assertSame((string) $invitation->getUuid(), $client->getRequest()->getSession()->get('invitation_uuid'));
        self::assertSame($game->getGameId(), $client->getRequest()->getSession()->get('game_id'));
        $client->request(Request::METHOD_GET, '/api/login/success');
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
    }

    public function testBlankPayloadReportsEveryFieldAsRequired(): void
    {
        $client = self::createClient();

        $payload = $this->postRegistration($client, ['email' => '', 'username' => '', 'plainPassword' => ''], Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['email', 'REQUIRED', 'Please enter an email address'], ['username', 'REQUIRED', 'Please enter a username'], ['plainPassword', 'REQUIRED', 'Please enter a password']]);
    }

    public function testInvalidEmailReportsInvalidEmail(): void
    {
        $client = self::createClient();

        $payload = $this->postRegistration($client, ['email' => 'abc'] + $this->validBody(), Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['email', 'INVALID_EMAIL', 'Please enter a valid email address']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function companyEmails(): iterable
    {
        yield 'lowercase' => ['alice@db-n.com'];
        yield 'mixed case with trailing space' => ['Alice@DB-N.com '];
    }

    #[DataProvider('companyEmails')]
    public function testCompanyDomainEmailRegisters(string $email): void
    {
        $client = self::createClient();
        $body = ['email' => $email] + $this->validBody();

        $this->postRegistration($client, $body, Response::HTTP_CREATED);

        self::assertInstanceOf(User::class, self::getContainer()->get(UserRepository::class)->findOneBy(['email' => trim($email)]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignDomainEmails(): iterable
    {
        yield 'other domain' => ['alice@gmail.com'];
        yield 'company domain as subdomain of another' => ['alice@db-n.com.evil.com'];
        yield 'subdomain of the company domain' => ['alice@sub.db-n.com'];
        yield 'company domain with a prefix' => ['alice@xdb-n.com'];
    }

    #[DataProvider('foreignDomainEmails')]
    public function testForeignDomainEmailIsRejectedAndCreatesNoUser(string $email): void
    {
        $client = self::createClient();
        $body = ['email' => $email] + $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['email', 'EMAIL_DOMAIN_NOT_ALLOWED', 'Please register with your @db-n.com email address']]);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $body['username']]));
    }

    public function testShortPasswordReportsTooShort(): void
    {
        $client = self::createClient();

        $payload = $this->postRegistration($client, ['plainPassword' => 'abc'] + $this->validBody(), Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['plainPassword', 'TOO_SHORT', 'Your password should be at least 6 characters long.']]);
    }

    public function testFiveCharacterPasswordIsRejectedAndSixIsAccepted(): void
    {
        $client = self::createClient();

        $rejected = $this->postRegistration($client, ['plainPassword' => '12345'] + $this->validBody(), Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postRegistration($client, ['plainPassword' => '123456'] + $this->validBody(), Response::HTTP_CREATED);

        $this->assertValidationFailed($rejected, [['plainPassword', 'TOO_SHORT', 'Your password should be at least 6 characters long.']]);
    }

    public function testWrongTypedFieldReportsInvalidType(): void
    {
        $client = self::createClient();
        $body = ['username' => 123] + $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['username', 'INVALID_TYPE', 'This value should be of type string.']]);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
    }

    public function testUnknownFieldsAreRejected(): void
    {
        $client = self::createClient();
        $body = ['_csrf_token' => 'token', 'agreeTerms' => true] + $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [
            ['_csrf_token', 'UNKNOWN_FIELD', 'This attribute was not expected.'],
            ['agreeTerms', 'UNKNOWN_FIELD', 'This attribute was not expected.'],
        ]);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
    }

    public function testEmailAndUsernameAreSavedTrimmed(): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $this->postRegistration($client, ['email' => ' '.$body['email'].' ', 'username' => ' '.$body['username'].' '] + $body, Response::HTTP_CREATED);

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame($body['username'], $user->getUsername());
    }

    public function testBlankUsernameReportsOnlyTheMissingValue(): void
    {
        $client = self::createClient();

        $payload = $this->postRegistration($client, ['username' => '   '] + $this->validBody(), Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertValidationFailed($payload, [['username', 'REQUIRED', 'Please enter a username']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'broken JSON' => ['{"email":'];
        yield 'empty body' => [''];
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedJsonReturnsInvalidJsonBodyError(string $content): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_POST, '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $client->getResponse()->getContent());
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['success' => false, 'error' => 'REQUEST_INVALID_JSON_BODY', 'message' => 'The request body is not valid JSON.'], $payload);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function nonJsonContentTypes(): iterable
    {
        yield 'text/plain' => [['CONTENT_TYPE' => 'text/plain']];
        yield 'no Content-Type' => [[]];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('nonJsonContentTypes')]
    public function testNonJsonContentTypeAnswers415NotAJsonError(array $server): void
    {
        $client = self::createClient();
        $body = $this->validBody();

        $client->request(Request::METHOD_POST, '/api/register', [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('REQUEST_INVALID_JSON_BODY', (string) $client->getResponse()->getContent());
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
    }

    /**
     * The serializer reads a scalar or a list as an array, so its keys count as undeclared.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function nonObjectJsonBodies(): iterable
    {
        yield 'string' => ['"alice"', ['0']];
        yield 'number' => ['123', ['0']];
        yield 'list' => ['[1,2]', ['0', '1']];
    }

    /**
     * @param list<string> $undeclaredKeys
     */
    #[DataProvider('nonObjectJsonBodies')]
    public function testJsonThatIsNotAnObjectReportsEveryFieldAsMissing(string $content, array $undeclaredKeys): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_POST, '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, (string) $client->getResponse()->getContent());
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $unknown = array_map(static fn (string $key): array => [$key, 'UNKNOWN_FIELD', 'This attribute was not expected.'], $undeclaredKeys);
        $this->assertValidationFailed($payload, [...$unknown, ['email', 'REQUIRED', 'Please enter an email address'], ['username', 'REQUIRED', 'Please enter a username'], ['plainPassword', 'REQUIRED', 'Please enter a password']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function takenFields(): iterable
    {
        yield 'email' => ['email'];
        yield 'username' => ['username'];
    }

    #[DataProvider('takenFields')]
    public function testTakenEmailOrUsernameAnswers409AndLogsNobodyIn(string $takenField): void
    {
        $client = self::createClient();
        $existing = $this->validBody();
        $this->postRegistration($client, $existing, Response::HTTP_CREATED);
        $client->request(Request::METHOD_POST, '/api/logout');
        $client->getCookieJar()->clear();
        $body = [$takenField => $existing[$takenField]] + $this->validBody();

        $payload = $this->postRegistration($client, $body, Response::HTTP_CONFLICT);

        self::assertSame(
            ['success' => false, 'error' => 'REGISTRATION_ACCOUNT_EXISTS', 'message' => 'An account with these details already exists.'],
            $payload,
        );
        self::assertNull($client->getCookieJar()->get(self::REMEMBER_COOKIE));
        $client->request(Request::METHOD_GET, '/api/login/success');
        $loginPayload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($loginPayload);
        self::assertFalse($loginPayload['success']);
    }

    public function testInvalidAndMalformedRequestsCountAgainstTheLimit(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.10'];

        for ($i = 1; $i <= 20; ++$i) {
            $content = 0 === $i % 2 ? '{"email":' : json_encode(['email' => 'not-an-email'], JSON_THROW_ON_ERROR);
            $client->request(Request::METHOD_POST, '/api/register', [], [], $server, $content);
            self::assertResponseStatusCodeSame(0 === $i % 2 ? Response::HTTP_BAD_REQUEST : Response::HTTP_UNPROCESSABLE_ENTITY, 'Request '.$i);
        }

        $client->request(Request::METHOD_POST, '/api/register', [], [], $server, json_encode($this->validBody(), JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testTwentyFirstRegistrationFromOneIpAnswers429AndCreatesNoUser(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.7'];

        for ($i = 1; $i <= 20; ++$i) {
            // Failed requests count too, so mixing outcomes proves "every request counts".
            $body = ['plainPassword' => 0 === $i % 2 ? 'short' : 'secret123'] + $this->validBody();
            $client->request(Request::METHOD_POST, '/api/register', [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));
            self::assertNotSame(Response::HTTP_TOO_MANY_REQUESTS, $client->getResponse()->getStatusCode(), 'Request '.$i);
        }

        $body = $this->validBody();
        $client->request(Request::METHOD_POST, '/api/register', [], [], $server, json_encode($body, JSON_THROW_ON_ERROR));

        $response = $client->getResponse();
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode(), (string) $response->getContent());
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['success']);
        self::assertSame('REGISTRATION_RATE_LIMITED', $payload['error']);
        self::assertSame('Too many registration attempts. Try again later.', $payload['message']);
        self::assertArrayNotHasKey('errors', $payload);
        self::assertStringNotContainsString('Exception', (string) $response->getContent());
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]));
    }

    public function testRegistrationLimitIsPerClientIp(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $payload = json_encode(['email' => '', 'username' => '', 'plainPassword' => ''], JSON_THROW_ON_ERROR);
        for ($i = 0; $i < 21; ++$i) {
            $client->request(Request::METHOD_POST, '/api/register', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.8'], $payload);
        }
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $client->request(Request::METHOD_POST, '/api/register', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.9'], $payload);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testForwardedForEntriesAddedByTheClientDoNotOpenAFreshBucket(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $trustedProxies = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();
        // Prod trusts REMOTE_ADDR, which is Caddy on the Compose network.
        Request::setTrustedProxies(['172.18.0.5'], Request::HEADER_X_FORWARDED_FOR);

        try {
            $payload = json_encode(['email' => '', 'username' => '', 'plainPassword' => ''], JSON_THROW_ON_ERROR);
            for ($i = 1; $i <= 21; ++$i) {
                $client->request(Request::METHOD_POST, '/api/register', [], [], [
                    'CONTENT_TYPE' => 'application/json',
                    'REMOTE_ADDR' => '172.18.0.5',
                    'HTTP_X_FORWARDED_FOR' => sprintf('198.51.%d.1, 93.184.216.34', $i),
                ], $payload);
            }
            self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

            $client->request(Request::METHOD_POST, '/api/register', [], [], [
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => '172.18.0.5',
                'HTTP_X_FORWARDED_FOR' => '93.184.216.35',
            ], $payload);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet & 63);
        }
    }

    private function createGame(EntityManagerInterface $entityManager, GameStatus $status): Game
    {
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStartScore(301)
            ->setOutRule(OutRule::Single)
            ->setStatus($status);
        $entityManager->persist($game);
        $entityManager->flush();

        return $game;
    }

    private function createInvitation(EntityManagerInterface $entityManager, Game $game): Invitation
    {
        $invitation = new Invitation()->setUuid(Uuid::v4())->setGame($game);
        $entityManager->persist($invitation);
        $entityManager->flush();

        return $invitation;
    }

    private function scanInvitation(KernelBrowser $client, Invitation $invitation): void
    {
        $client->request(Request::METHOD_GET, sprintf('/api/invite/join/%s', $invitation->getUuid()));
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
    }

    private function makeUnjoinable(EntityManagerInterface $entityManager, Game $game, string $errorCode): void
    {
        match ($errorCode) {
            'GAME_ALREADY_STARTED' => $game->setStatus(GameStatus::Started),
            'GAME_JOIN_NOT_ALLOWED' => $game->setStatus(GameStatus::Aborted),
            'GAME_ROOM_FULL' => $this->fillRoom($entityManager, $game),
            'GAME_NOT_FOUND' => $entityManager->remove($game),
            default => self::fail(sprintf('Unexpected error code: %s', $errorCode)),
        };
        $entityManager->flush();
    }

    private function fillRoom(EntityManagerInterface $entityManager, Game $game): void
    {
        for ($position = 1; $position <= 10; ++$position) {
            $member = TestUserFactory::create($entityManager, self::USER_PREFIX, 'm'.$position, ['ROLE_PLAYER']);
            $entityManager->persist(
                new GamePlayers()
                    ->setGame($game)
                    ->setPlayer($member)
                    ->setPosition($position)
                    ->setDisplayNameSnapshot((string) $member->getUsername())
            );
        }
    }

    /**
     * Logs out, then logs the same player in through the login form, optionally after
     * scanning an invitation, and returns the redirect that login answers with.
     *
     * @param array{email: string, username: string, plainPassword: string} $body
     */
    private function loginRedirect(KernelBrowser $client, array $body, ?Invitation $invitation): string
    {
        $client->request(Request::METHOD_POST, '/api/logout');
        if ($invitation instanceof Invitation) {
            $this->scanInvitation($client, $invitation);
        }
        SameOriginLogin::post($client, $body['email'], $body['plainPassword']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $client->getResponse()->getContent());
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame($invitation instanceof Invitation, isset($payload['gameId']));
        self::assertIsString($payload['redirect'] ?? null);

        return $payload['redirect'];
    }

    private function assertInvitationCleared(KernelBrowser $client): void
    {
        self::assertNull($client->getRequest()->getSession()->get('invitation_uuid'));
        self::assertNull($client->getRequest()->getSession()->get('game_id'));
    }

    private function assertLoggedInAs(KernelBrowser $client, string $email): void
    {
        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame($email, $payload['email'] ?? null, (string) $client->getResponse()->getContent());
        self::assertArrayNotHasKey('invitationError', $payload);
    }

    /**
     * @return array{email: string, username: string, plainPassword: string}
     */
    private function validBody(): array
    {
        $suffix = bin2hex(random_bytes(4));

        return [
            'email' => sprintf('register-%s@db-n.com', $suffix),
            'username' => sprintf('register_%s', $suffix),
            'plainPassword' => 'secret123',
        ];
    }

    /**
     * @param array<array-key, mixed>             $payload
     * @param list<array{string, string, string}> $expected field, code and message of each violation, in order
     */
    private function assertValidationFailed(array $payload, array $expected): void
    {
        self::assertFalse($payload['success']);
        self::assertSame('REQUEST_VALIDATION_FAILED', $payload['error']);
        self::assertSame('The request body failed validation.', $payload['message']);
        self::assertArrayNotHasKey('errors', $payload);
        $violations = $payload['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertSame($expected, array_map(
            static function (mixed $violation): array {
                self::assertIsArray($violation);

                return [$violation['field'] ?? null, $violation['code'] ?? null, $violation['message'] ?? null];
            },
            $violations,
        ));
    }

    /**
     * Asserts the status before decoding, so a 500 error page fails on the status, not on the JSON.
     *
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function postRegistration(KernelBrowser $client, array $body, int $expectedStatus): array
    {
        $client->request(Request::METHOD_POST, '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($expectedStatus, (string) $client->getResponse()->getContent());

        $payload = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
