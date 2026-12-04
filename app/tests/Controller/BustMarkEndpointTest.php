<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Enum\GameStatus;
use App\Tests\Support\TestSeatFactory;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

final class BustMarkEndpointTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $gameId;
    /** @var list<int> */
    private array $players = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admin = TestUserFactory::create($em, 'bustmark', 'admin', ['ROLE_ADMIN']);
        $game = new Game()->setDate(new DateTimeImmutable())->setStatus(GameStatus::Started)->setRound(1);
        $em->persist($game);
        foreach (['anna', 'boris', 'vika'] as $index => $name) {
            $player = TestUserFactory::create($em, 'bustmark', $name, ['ROLE_PLAYER']);
            $seat = TestSeatFactory::create($player)->setPosition($index + 1)->setScore(2 === $index ? 2 : 301);
            $game->addGamePlayer($seat);
            $em->persist($seat);
            $em->flush();
            $this->players[] = (int) $player->getId();
        }
        $em->flush();
        $this->gameId = (int) $game->getGameId();
        $this->client->loginUser($admin);
    }

    public function testBustMarkPersistsAcrossRoundAndClearsAtNextTurn(): void
    {
        foreach ([0, 1] as $player) {
            for ($i = 0; $i < 3; ++$i) {
                $this->throwDart($player, 1);
            }
        }
        $bust = $this->throwDart(2, 3);
        $this->assertMark($bust, 2, true);
        $this->assertGetMark(2, true);
        for ($i = 0; $i < 3; ++$i) {
            $ack = $this->throwDart(0, 1);
            $this->assertMark($ack, 2, true);
            $this->assertGetMark(2, true);
        }
        for ($i = 0; $i < 3; ++$i) {
            $ack = $this->throwDart(1, 1);
            $expected = $i < 2;
            $this->assertMark($ack, 2, $expected);
            $this->assertGetMark(2, $expected);
        }
    }

    public function testUndoBustReturnsDeletedThrowIdAndRestoresMark(): void
    {
        foreach ([0, 1] as $player) {
            for ($i = 0; $i < 3; ++$i) {
                $this->throwDart($player, 1);
            }
        }
        $bust = $this->throwDart(2, 3);
        $this->client->request(Request::METHOD_DELETE, sprintf('/api/game/%d/throw/delta', $this->gameId));
        self::assertResponseIsSuccessful();
        $undo = $this->decodeResponse();
        self::assertIsArray($bust['throw'] ?? null);
        self::assertIsArray($undo['undoneThrow'] ?? null);
        self::assertSame($bust['throw']['id'] ?? null, $undo['undoneThrow']['id'] ?? null);
        $this->assertMark($undo, 2, false);
        $this->assertGetMark(2, false);
    }

    /** @return array<string, mixed> */
    private function throwDart(int $player, int $value): array
    {
        $this->client->request(Request::METHOD_POST, sprintf('/api/game/%d/throw/delta', $this->gameId), [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['playerId' => $this->players[$player], 'value' => $value], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->decodeResponse();
    }

    /** @param array<string, mixed> $ack */
    private function assertMark(array $ack, int $player, bool $expected): void
    {
        $found = false;
        $delta = $ack['scoreboardDelta'] ?? null;
        self::assertIsArray($delta);
        $changedPlayers = $delta['changedPlayers'] ?? null;
        self::assertIsArray($changedPlayers);
        foreach ($changedPlayers as $row) {
            self::assertIsArray($row);
            self::assertIsBool($row['isBust'] ?? null);
            if (($row['playerId'] ?? null) === $this->players[$player]) {
                self::assertSame($expected, $row['isBust']);
                $found = true;
            }
        }
        self::assertTrue($found, 'Participant missing from scoreboard');
    }

    private function assertGetMark(int $player, bool $expected): void
    {
        $this->client->request(Request::METHOD_GET, sprintf('/api/game/%d', $this->gameId));
        self::assertResponseIsSuccessful();
        $state = $this->decodeResponse();
        $players = $state['players'] ?? null;
        self::assertIsArray($players);
        foreach ($players as $row) {
            self::assertIsArray($row);
            if (($row['id'] ?? null) === $this->players[$player]) {
                self::assertSame($expected, $row['isBust'] ?? null);

                return;
            }
        }
        self::fail('Participant missing from game');
    }

    /** @return array<string, mixed> */
    private function decodeResponse(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $result */
        $result = $decoded;

        return $result;
    }
}
