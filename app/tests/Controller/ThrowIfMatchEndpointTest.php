<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Throw and undo take an optional If-Match state version, so a repeated request answers 409
 * instead of recording a second dart or undoing a second throw.
 */
final class ThrowIfMatchEndpointTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $player;
    private int $gameId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $admin = TestUserFactory::create($this->entityManager, 'ifmatch', 'admin', ['ROLE_ADMIN']);
        $this->player = TestUserFactory::create($this->entityManager, 'ifmatch', 'player', ['ROLE_PLAYER']);
        $game = new Game()->setDate(new DateTimeImmutable())->setStatus(GameStatus::Started)->setRound(1);
        $this->entityManager->persist($game);
        $seat = TestSeatFactory::create($this->player)->setPosition(1)->setScore(301);
        $game->addGamePlayer($seat);
        $this->entityManager->persist($seat);
        $this->entityManager->flush();
        $this->gameId = (int) $game->getGameId();
        $this->client->loginUser($admin);
    }

    public function testRepeatedThrowWithTheSameVersionAnswers409AndRecordsOneThrow(): void
    {
        $version = $this->currentVersion();

        $first = $this->throwDart('"'.$version.'"');
        self::assertSame(Response::HTTP_OK, $first->getStatusCode(), (string) $first->getContent());

        $second = $this->throwDart('"'.$version.'"');

        $this->assertVersionMismatch($second);
        self::assertSame(1, $this->throwCount());
    }

    public function testRepeatedUndoWithTheSameVersionAnswers409AndUndoesOneThrow(): void
    {
        $this->throwDart(null);
        $this->throwDart(null);
        $version = $this->currentVersion();

        $first = $this->undo('"'.$version.'"');
        self::assertSame(Response::HTTP_OK, $first->getStatusCode(), (string) $first->getContent());

        $second = $this->undo('"'.$version.'"');

        $this->assertVersionMismatch($second);
        self::assertSame(1, $this->throwCount());
    }

    public function testThrowAndUndoWithTheCurrentVersionInAListSucceed(): void
    {
        $throw = $this->throwDart('"stale", "'.$this->currentVersion().'"');
        self::assertSame(Response::HTTP_OK, $throw->getStatusCode(), (string) $throw->getContent());

        $undo = $this->undo('"'.$this->currentVersion().'"');
        self::assertSame(Response::HTTP_OK, $undo->getStatusCode(), (string) $undo->getContent());
        self::assertSame(0, $this->throwCount());
    }

    public function testThrowAndUndoWithAStarSucceed(): void
    {
        $throw = $this->throwDart('*');
        self::assertSame(Response::HTTP_OK, $throw->getStatusCode(), (string) $throw->getContent());
        self::assertSame(1, $this->throwCount());

        $undo = $this->undo('*');
        self::assertSame(Response::HTTP_OK, $undo->getStatusCode(), (string) $undo->getContent());
        self::assertSame(0, $this->throwCount());
    }

    public function testWeakTagOfTheCurrentVersionAnswers409(): void
    {
        $this->throwDart(null);
        $weak = 'W/"'.$this->currentVersion().'"';

        $this->assertVersionMismatch($this->throwDart($weak));
        $this->assertVersionMismatch($this->undo($weak));
        self::assertSame(1, $this->throwCount());
    }

    public function testThrowAndUndoInTheLobbyAnswerThrowNotAllowedBeforeTheVersionCheck(): void
    {
        $this->entityManager->getConnection()->executeStatement('UPDATE game SET status = ? WHERE game_id = ?', [GameStatus::Lobby->value, $this->gameId]);

        foreach ([$this->throwDart('"stale"'), $this->undo('"stale"')] as $response) {
            self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('"GAME_THROW_NOT_ALLOWED"', (string) $response->getContent());
        }
    }

    private function currentVersion(): string
    {
        $this->client->request(Request::METHOD_GET, sprintf('/api/game/%d', $this->gameId));
        $etag = (string) $this->client->getResponse()->headers->get('ETag');
        self::assertMatchesRegularExpression('/^"[0-9a-f]{64}"$/', $etag);
        $this->entityManager->clear();

        return trim($etag, '"');
    }

    private function throwDart(?string $ifMatch): Response
    {
        return $this->request(Request::METHOD_POST, $ifMatch, ['playerId' => (int) $this->player->getId(), 'value' => 1]);
    }

    private function undo(?string $ifMatch): Response
    {
        return $this->request(Request::METHOD_DELETE, $ifMatch);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(string $method, ?string $ifMatch, array $payload = []): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $ifMatch) {
            $server['HTTP_IF_MATCH'] = $ifMatch;
        }
        $uri = sprintf('/api/game/%d/throw/delta', $this->gameId);
        $this->client->request($method, $uri, [], [], $server, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->entityManager->clear();

        return $this->client->getResponse();
    }

    private function assertVersionMismatch(Response $response): void
    {
        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertFalse($body['success']);
        self::assertSame('GAME_STATE_VERSION_MISMATCH', $body['error']);
        self::assertIsString($body['message']);
        self::assertSame($this->currentVersion(), $body['stateVersion']);
    }

    private function throwCount(): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM round_throws WHERE game_id = ?', [$this->gameId]);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
