<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Tests\Support\SameOriginLogin;
use App\Tests\Support\TestUserFactory;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\DataCollector\SecurityDataCollector;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * A player stays logged in for 7 days after the last visit through a remember-me cookie
 * (docs/adr/0002-player-remembered-login.md). The admin account on the shared tablet
 * never gets one.
 */
final class RememberedLoginTest extends WebTestCase
{
    private const string USER_PREFIX = 'remembered';
    private const string LOGIN_PASSWORD = 'remembered-secret';
    private const string REMEMBER_COOKIE = 'REMEMBERME';
    private const int SEVEN_DAYS = 604800;

    public function testPlayerStaysAuthenticatedAfterLosingTheSession(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->dropSessionCookie($client);

        $client->request(Request::METHOD_GET, '/api/login/success');

        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $client->getResponse()->getContent());
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame($player->getId(), $payload['id'] ?? null);
    }

    public function testVisitWithinSevenDaysReissuesTheCookieWithAFreshLifetime(): void
    {
        $client = self::createClient();
        $player = $this->createUser('reissue', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->dropSessionCookie($client);
        $this->backdateTokens(self::SEVEN_DAYS / 2);

        $client->request(Request::METHOD_GET, '/api/login/success');

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $cookie = $this->rememberCookie($client);
        self::assertNotNull($cookie);
        self::assertEqualsWithDelta(time() + self::SEVEN_DAYS, $cookie->getExpiresTime(), 60);
    }

    public function testPlayerWhoseLastVisitWasOverSevenDaysAgoIsNotAuthenticated(): void
    {
        $client = self::createClient();
        $player = $this->createUser('expired', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->dropSessionCookie($client);
        $this->backdateTokens(self::SEVEN_DAYS + 3600);

        $client->request(Request::METHOD_POST, '/api/room/create');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(['success' => false, 'error' => 'AUTHENTICATION_REQUIRED', 'message' => 'Unauthorized'], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertFalse($this->isAuthenticated($client));
    }

    public function testParallelRequestsWithTheSameCookieStayAuthenticated(): void
    {
        $client = self::createClient();
        $player = $this->createUser('parallel', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->dropSessionCookie($client);
        $this->backdateTokens(self::SEVEN_DAYS / 2);
        $staleCookie = $this->rememberCookie($client);
        self::assertNotNull($staleCookie);

        // The first request rotates the token. A second request sent before the browser saw
        // the new cookie still presents the old value and must not be treated as theft.
        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertTrue($this->isAuthenticated($client));

        $this->dropSessionCookie($client);
        $client->getCookieJar()->set($staleCookie);
        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertTrue($this->isAuthenticated($client));
    }

    public function testRememberedPlayerReachesOnlyWhatASessionPlayerReaches(): void
    {
        $client = self::createClient();
        $player = $this->createUser('matrix', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $client->request(Request::METHOD_POST, '/api/room/create');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $sessionBody = $client->getResponse()->getContent();
        self::assertSame(['success' => false, 'error' => 'ACCESS_DENIED', 'message' => 'Forbidden'], json_decode((string) $sessionBody, true, 512, JSON_THROW_ON_ERROR));

        $this->dropSessionCookie($client);
        $client->request(Request::METHOD_POST, '/api/room/create');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($sessionBody, $client->getResponse()->getContent());

        $this->dropSessionCookie($client);
        $client->request(Request::METHOD_GET, '/api/player/current-game');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['gameId' => null, 'status' => null], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testVisitWithALiveSessionRefreshesTheTokenAndCookie(): void
    {
        $client = self::createClient();
        $player = $this->createUser('session', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->backdateTokens(self::SEVEN_DAYS / 2);

        $client->request(Request::METHOD_GET, '/api/login/success');

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertEqualsWithDelta(time(), $this->lastUsedTimestamp(), 60);
        $cookie = $this->rememberCookie($client);
        self::assertNotNull($cookie);
        self::assertEqualsWithDelta(time() + self::SEVEN_DAYS, $cookie->getExpiresTime(), 60);
    }

    public function testSessionRestoredFromTheCookieKeepsRefreshingTheToken(): void
    {
        $client = self::createClient();
        $player = $this->createUser('restored', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        $this->dropSessionCookie($client);
        $this->backdateTokens(self::SEVEN_DAYS / 2);

        // The cookie restores the login and starts a new session. The authenticator looks the
        // series up once; a second refresh in the same request would look it up again.
        $client->enableProfiler();
        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertTrue($this->isAuthenticated($client));
        self::assertSame(1, $this->authenticatorLogins($client));
        self::assertSame(1, $this->tokenLookups($client));
        self::assertEqualsWithDelta(time(), $this->lastUsedTimestamp(), 60);

        // The next visit authenticates through the restored session, not through the cookie.
        $this->backdateTokens(self::SEVEN_DAYS / 2);
        $client->request(Request::METHOD_GET, '/api/login/success');

        self::assertTrue($this->isAuthenticated($client));
        self::assertSame(0, $this->authenticatorLogins($client));
        self::assertEqualsWithDelta(time(), $this->lastUsedTimestamp(), 60);
        $cookie = $this->rememberCookie($client);
        self::assertNotNull($cookie);
        self::assertEqualsWithDelta(time() + self::SEVEN_DAYS, $cookie->getExpiresTime(), 60);
    }

    public function testAdminLoginWithRememberMeParameterStillGetsNoCookie(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('adminparam', ['ROLE_ADMIN']);

        SameOriginLogin::postFields($client, [
            '_username' => (string) $admin->getEmail(),
            '_password' => self::LOGIN_PASSWORD,
            '_remember_me' => '1',
        ]);

        self::assertResponseIsSuccessful();
        self::assertNull($this->rememberCookie($client));
        self::assertSame(0, $this->tokenCount());
    }

    public function testPlayerLoginPurgesExpiredTokens(): void
    {
        $client = self::createClient();
        $player = $this->createUser('purge', ['ROLE_PLAYER']);
        $connection = self::getContainer()->get(Connection::class);
        $insert = 'INSERT INTO rememberme_token (series, value, lastUsed, class, username) VALUES (:series, :value, :lastUsed, :class, :username)';
        $connection->executeStatement($insert, [
            'series' => 'expired-series',
            'value' => 'unused',
            'lastUsed' => gmdate('Y-m-d H:i:s', time() - self::SEVEN_DAYS - 3600),
            'class' => User::class,
            'username' => 'gone@test.dev',
        ]);
        $connection->executeStatement($insert, [
            'series' => 'live-series',
            'value' => 'unused',
            'lastUsed' => gmdate('Y-m-d H:i:s', time() - 3600),
            'class' => User::class,
            'username' => 'still-here@test.dev',
        ]);

        $this->logIn($client, $player);

        $series = $connection->fetchFirstColumn('SELECT series FROM rememberme_token ORDER BY series');
        self::assertNotContains('expired-series', $series);
        self::assertContains('live-series', $series);
        self::assertCount(2, $series);
    }

    public function testAdminLoginGetsNoRememberCookie(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', ['ROLE_ADMIN']);

        $this->logIn($client, $admin);

        self::assertNull($this->rememberCookie($client));
        self::assertSame(0, $this->tokenCount());
    }

    public function testLogoutDeletesTheTokenAndClearsTheCookie(): void
    {
        $client = self::createClient();
        $player = $this->createUser('logout', ['ROLE_PLAYER']);

        $this->logIn($client, $player);
        self::assertSame(1, $this->tokenCount());

        $client->request(Request::METHOD_POST, '/api/logout');

        self::assertSame(0, $this->tokenCount());
        self::assertNull($this->rememberCookie($client));
        $this->dropSessionCookie($client);
        $client->request(Request::METHOD_GET, '/api/login/success');
        self::assertFalse($this->isAuthenticated($client));
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $label, array $roles): User
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $user = TestUserFactory::create($entityManager, self::USER_PREFIX, $label, $roles);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, self::LOGIN_PASSWORD));
        $entityManager->flush();

        return $user;
    }

    private function logIn(KernelBrowser $client, User $user): void
    {
        SameOriginLogin::post($client, (string) $user->getEmail(), self::LOGIN_PASSWORD);
        self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());
    }

    private function isAuthenticated(KernelBrowser $client): bool
    {
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return true === ($payload['success'] ?? null);
    }

    private function dropSessionCookie(KernelBrowser $client): void
    {
        $jar = $client->getCookieJar();
        foreach ($jar->all() as $cookie) {
            if (self::REMEMBER_COOKIE !== $cookie->getName()) {
                $jar->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }

    private function rememberCookie(KernelBrowser $client): ?Cookie
    {
        return $client->getCookieJar()->get(self::REMEMBER_COOKIE);
    }

    private function backdateTokens(int $seconds): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE rememberme_token SET lastUsed = :lastUsed',
            ['lastUsed' => gmdate('Y-m-d H:i:s', time() - $seconds)],
        );
    }

    private function lastUsedTimestamp(): int
    {
        $lastUsed = self::getContainer()->get(Connection::class)->fetchOne('SELECT lastUsed FROM rememberme_token');
        self::assertIsString($lastUsed);

        return (int) strtotime($lastUsed.' UTC');
    }

    /**
     * Counts the firewall authenticators that logged the user in during the last request. A
     * request that the session authenticates runs none; a remember-me restore runs one.
     */
    private function authenticatorLogins(KernelBrowser $client): int
    {
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $securityCollector = $profile->getCollector('security');
        self::assertInstanceOf(SecurityDataCollector::class, $securityCollector);
        $authenticators = $securityCollector->getAuthenticators();
        if ($authenticators instanceof Data) {
            $authenticators = $authenticators->getValue(true);
        }
        self::assertIsArray($authenticators);
        $logins = 0;
        foreach ($authenticators as $authenticator) {
            self::assertIsArray($authenticator);
            if (true === ($authenticator['authenticated'] ?? null)) {
                ++$logins;
            }
        }

        return $logins;
    }

    /**
     * Counts the last request's reads of the token table. Each remember-me cookie the request
     * consumes reads its series at least once.
     */
    private function tokenLookups(KernelBrowser $client): int
    {
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $dbCollector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $dbCollector);
        $lookups = 0;
        foreach ($dbCollector->getQueries() as $queries) {
            self::assertIsArray($queries);
            foreach ($queries as $query) {
                self::assertIsArray($query);
                self::assertIsString($query['sql']);
                if (1 === preg_match('/^\s*SELECT\b.*\bFROM rememberme_token\b/is', $query['sql'])) {
                    ++$lookups;
                }
            }
        }

        return $lookups;
    }

    private function tokenCount(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM rememberme_token');
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
