<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Exception\ApiHttpException;
use App\Service\Invitation\InvitationServiceInterface;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contract with the frontend: the type discriminator, 409 for unfinished summaries,
 * 400 for non-integer pagination parameters, and the key order of the rematch body.
 */
final class ApiContractEndpointTest extends WebTestCase
{
    private const string USER_PREFIX = 'apicontract';

    public function testServerApiExceptionKeepsErrorLogLevel(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);
        $service = self::createStub(InvitationServiceInterface::class);
        $service->method('getInvitationPayload')->willThrowException(new ApiHttpException('TEST_ERROR', 500, 'Test failure'));
        self::getContainer()->set(InvitationServiceInterface::class, $service);
        $handler = new TestHandler();
        $logger = self::getContainer()->get('monolog.logger.request');
        $logger->pushHandler($handler);
        $client->request(Request::METHOD_POST, sprintf('/api/invite/create/%d', $gameId));
        self::assertResponseStatusCodeSame(500);
        $records = array_values(array_filter($handler->getRecords(), static fn (LogRecord $record): bool => ($record->context['exception'] ?? null) instanceof ApiHttpException));
        self::assertCount(1, $records);
        self::assertSame('request', $records[0]->channel);
        self::assertGreaterThanOrEqual(Level::Error->value, $records[0]->level->value);
    }

    public function testFullStateResponseAndAcksCarryTypeDiscriminator(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Started);
        $client->loginUser($admin);

        $state = $this->requestJson($client, Request::METHOD_GET, sprintf('/api/game/%d', $gameId));
        self::assertSame('full-state', $state['type'] ?? null);

        $throw = $this->requestJson(
            $client,
            Request::METHOD_POST,
            sprintf('/api/game/%d/throw/delta', $gameId),
            (string) json_encode(['playerId' => $player->getId(), 'value' => 20]),
        );
        self::assertSame('ack', $throw['type'] ?? null);

        $undo = $this->requestJson($client, Request::METHOD_DELETE, sprintf('/api/game/%d/throw/delta', $gameId));
        self::assertSame('ack', $undo['type'] ?? null);
    }

    public function testRematchBodyListsSuccessGameIdAndInvitationLinkInThatOrder(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Finished);
        $client->loginUser($admin);

        $body = $this->requestJson($client, Request::METHOD_POST, sprintf('/api/room/%d/rematch', $gameId), null, Response::HTTP_CREATED);

        self::assertSame(['success', 'gameId', 'invitationLink'], array_keys($body));
        self::assertTrue($body['success']);
        self::assertIsInt($body['gameId']);
        self::assertIsString($body['invitationLink']);
        self::assertStringStartsWith('/api/invite/join/', $body['invitationLink']);
    }

    public function testGuestBodyKeepsItsKeysOrderAndNullPlacement(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);

        $body = $this->requestJson($client, Request::METHOD_POST, sprintf('/api/room/%d/guest', $gameId), (string) json_encode(['username' => 'Alex']));

        self::assertIsArray($body['player'] ?? null);
        self::assertIsInt($body['player']['id'] ?? null);
        self::assertSame([
            'success' => true,
            'player' => [
                'id' => $body['player']['id'],
                'name' => 'Alex',
                'position' => 2,
                'placement' => null,
                'isGuest' => true,
            ],
        ], $body);
    }

    public function testGuestNameWithApostropheParsesToTheSameValue(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);

        $body = $this->requestJson($client, Request::METHOD_POST, sprintf('/api/room/%d/guest', $gameId), (string) json_encode(['username' => "O'Brien"]));

        self::assertIsArray($body['player'] ?? null);
        self::assertSame("O'Brien", $body['player']['name'] ?? null);
    }

    public function testPositionsBodyIsOnlySuccess(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);

        $this->requestJson($client, Request::METHOD_POST, sprintf('/api/room/%d/positions', $gameId), (string) json_encode([
            'positions' => [['playerId' => (int) $player->getId(), 'position' => 1]],
        ]));

        self::assertSame('{"success":true}', $client->getResponse()->getContent());
    }

    public function testInvitationBodyKeepsItsKeysOrderAndValues(): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);

        $body = $this->requestJson($client, Request::METHOD_POST, sprintf('/api/invite/create/%d', $gameId));

        self::assertIsString($body['invitationLink'] ?? null);
        self::assertStringStartsWith('/api/invite/join/', $body['invitationLink']);
        self::assertSame([
            'success' => true,
            'gameId' => $gameId,
            'invitationLink' => $body['invitationLink'],
            'users' => [['id' => $player->getId(), 'username' => $player->getDisplayName()]],
        ], $body);
    }

    public function testGuestPositionsAndInvitationDocsReferenceTheirResponseDtos(): void
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('nelmio:apidoc:dump'));
        $tester->execute(['--format' => 'json']);
        $doc = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        $paths = $doc['paths'] ?? null;
        self::assertIsArray($paths);

        foreach ([
            '/api/room/{id}/guest' => 'GuestPlayerResponseDto',
            '/api/room/{id}/positions' => 'SuccessResponseDto',
            '/api/invite/create/{id}' => 'InvitationResponseDto',
        ] as $path => $schema) {
            $pathItem = $paths[$path] ?? null;
            self::assertIsArray($pathItem);
            $post = $pathItem['post'] ?? null;
            self::assertIsArray($post);
            $responses = $post['responses'] ?? null;
            self::assertIsArray($responses);
            $response200 = $responses['200'] ?? null;
            self::assertIsArray($response200);
            $content = $response200['content'] ?? null;
            self::assertIsArray($content);
            $jsonContent = $content['application/json'] ?? null;
            self::assertIsArray($jsonContent);
            $responseSchema = $jsonContent['schema'] ?? null;
            self::assertIsArray($responseSchema);

            self::assertSame(
                '#/components/schemas/'.$schema,
                $responseSchema['$ref'] ?? null,
                $path,
            );
        }

        $components = $doc['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);

        $guest = $schemas['GuestPlayerResponseDto'] ?? null;
        self::assertIsArray($guest);
        $guestProperties = $guest['properties'] ?? null;
        self::assertIsArray($guestProperties);
        $guestPlayerProp = $guestProperties['player'] ?? null;
        self::assertIsArray($guestPlayerProp);
        self::assertSame('#/components/schemas/GuestPlayerDto', $guestPlayerProp['$ref'] ?? null);

        $guestDto = $schemas['GuestPlayerDto'] ?? null;
        self::assertIsArray($guestDto);
        self::assertSame(['id', 'name', 'isGuest'], $guestDto['required'] ?? null);

        $invitation = $schemas['InvitationResponseDto'] ?? null;
        self::assertIsArray($invitation);
        self::assertSame(['success', 'gameId', 'invitationLink'], $invitation['required'] ?? null);
        $invitationProperties = $invitation['properties'] ?? null;
        self::assertIsArray($invitationProperties);
        $gameIdProp = $invitationProperties['gameId'] ?? null;
        self::assertIsArray($gameIdProp);
        self::assertArrayNotHasKey('nullable', $gameIdProp);
        $invitationLinkProp = $invitationProperties['invitationLink'] ?? null;
        self::assertIsArray($invitationLinkProp);
        self::assertArrayNotHasKey('nullable', $invitationLinkProp);
        $usersProp = $invitationProperties['users'] ?? null;
        self::assertIsArray($usersProp);
        $usersItems = $usersProp['items'] ?? null;
        self::assertIsArray($usersItems);
        $usersItemProperties = $usersItems['properties'] ?? null;
        self::assertIsArray($usersItemProperties);
        $usernameProp = $usersItemProperties['username'] ?? null;
        self::assertIsArray($usernameProp);
        self::assertTrue($usernameProp['nullable'] ?? null);
    }

    #[DataProvider('finishedRoutes')]
    public function testFinishedReturns409ForUnfinishedGame(string $routePattern): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Started);
        $client->loginUser($admin);

        $body = $this->requestJson($client, Request::METHOD_GET, sprintf($routePattern, $gameId), null, Response::HTTP_CONFLICT);

        self::assertSame('GAME_NOT_FINISHED', $body['error'] ?? null, (string) json_encode($body));
    }

    #[DataProvider('finishedRoutes')]
    public function testFinishedReturns200ForFinishedGame(string $routePattern): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Finished);
        $client->loginUser($admin);

        $this->requestJson($client, Request::METHOD_GET, sprintf($routePattern, $gameId));
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function finishedRoutes(): Iterator
    {
        yield 'singular route' => ['/api/game/%d/finished'];
    }

    #[DataProvider('badPagination')]
    public function testStatsEndpointsReturn400ForNonIntegerPagination(string $uri): void
    {
        $client = self::createClient();
        [$admin] = $this->users();
        $client->loginUser($admin);

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $client->getResponse()->getContent());
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function badPagination(): Iterator
    {
        yield 'overview offset NaN' => ['/api/games/overview?offset=NaN'];
        yield 'overview limit abc' => ['/api/games/overview?limit=abc'];
        yield 'player stats offset NaN' => ['/api/players/stats?offset=NaN'];
        yield 'player stats limit abc' => ['/api/players/stats?limit=abc'];
    }

    /**
     * @return Iterator<string, array{string, string}>
     */
    public static function badQueryParameters(): Iterator
    {
        yield 'player leave playerId abc' => [Request::METHOD_DELETE, '/api/room/%d?playerId=abc'];
        yield 'game state since array' => [Request::METHOD_GET, '/api/game/%d?since[]=x'];
        yield 'player stats sort array' => [Request::METHOD_GET, '/api/players/stats?sort[]=x'];
    }

    #[DataProvider('badQueryParameters')]
    public function testUnmappableQueryParameterAnswers400(string $method, string $uri): void
    {
        $client = self::createClient();
        [$admin, $player] = $this->users();
        $gameId = $this->createGame($player, GameStatus::Lobby);
        $client->loginUser($admin);

        $client->request($method, sprintf($uri, $gameId));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $client->getResponse()->getContent());
        self::assertSame(
            ['success' => false, 'error' => 'BAD_REQUEST', 'message' => 'Bad Request'],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function users(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $admin = TestUserFactory::create($entityManager, self::USER_PREFIX, 'admin', ['ROLE_ADMIN']);
        $player = TestUserFactory::create($entityManager, self::USER_PREFIX, 'player', ['ROLE_PLAYER']);
        $entityManager->flush();

        return [$admin, $player];
    }

    private function createGame(User $player, GameStatus $status): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStartScore(301)
            ->setOutRule(OutRule::Single)
            ->setStatus($status);
        $entityManager->persist($game);
        $seat = TestSeatFactory::create($player)->setPosition(1)->setScore(301)->setIsWinner(false);
        $game->addGamePlayer($seat);
        $entityManager->persist($seat);
        $entityManager->flush();

        return (int) $game->getGameId();
    }

    /**
     * @return array<string, mixed>
     */
    private function requestJson(KernelBrowser $client, string $method, string $uri, ?string $content = null, int $expectedStatus = Response::HTTP_OK): array
    {
        $client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], $content);
        self::assertResponseStatusCodeSame($expectedStatus, (string) $client->getResponse()->getContent());

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
