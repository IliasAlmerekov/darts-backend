<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Game;
use App\Entity\Round;
use App\Entity\RoundThrows;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Repository\RoundThrowsRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RoundThrowsRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private RoundThrowsRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repo = self::getContainer()->get(RoundThrowsRepository::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->em->close();
    }

    public function testFindEntityLatestForGameAndPlayer(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round = $this->createRound($game, 1);
        $playerA = $this->createUser('playerA');
        $playerB = $this->createUser('playerB');

        $this->createThrow($game, $round, $playerA, throwNumber: 1, value: 5, score: 5);
        $latestA = $this->createThrow($game, $round, $playerA, throwNumber: 2, value: 15, score: 20);
        $latestB = $this->createThrow($game, $round, $playerB, throwNumber: 1, value: 25, score: 25);
        $this->em->flush();

        $foundForGame = $this->repo->findEntityLatestForGame($this->requireGameId($game));
        $foundForPlayer = $this->repo->findLatestForGameAndPlayer($this->requireGameId($game), $this->requireUserId($playerA));

        self::assertSame($latestB->getThrowId(), $foundForGame?->getThrowId());
        self::assertSame($latestA->getThrowId(), $foundForPlayer?->getThrowId());
    }

    public function testFindCurrentRoundStateSnapshotReturnsAggregatedPerPlayerState(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round1 = $this->createRound($game, 1, finished: true);
        $round2 = $this->createRound($game, 2);

        $playerA = $this->createUser('snapshot-a');
        $playerB = $this->createUser('snapshot-b');

        $this->createThrow($game, $round1, $playerA, 1, 10, 10);
        $this->createThrow($game, $round2, $playerA, 1, 20, 30);
        $this->createThrow($game, $round2, $playerA, 2, 40, 70, isBust: true);
        $this->createThrow($game, $round2, $playerB, 1, 50, 50);
        $this->em->flush();

        $snapshot = $this->repo->findCurrentRoundStateSnapshot($this->requireGameId($game), 2);

        self::assertSame([
            $playerA->getId() => [
                'throwsCount' => 2,
                'lastThrowNumber' => 2,
                'lastThrowValue' => 40,
                'lastThrowBust' => true,
                'nonBustPoints' => 20,
            ],
            $playerB->getId() => [
                'throwsCount' => 1,
                'lastThrowNumber' => 1,
                'lastThrowValue' => 50,
                'lastThrowBust' => false,
                'nonBustPoints' => 50,
            ],
        ], $snapshot);
    }

    public function testFindCurrentRoundStateSnapshotSumsEachPlayersNonBustPointsOfTheRound(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round1 = $this->createRound($game, 1, finished: true);
        $round2 = $this->createRound($game, 2);

        $twoDarts = $this->createUser('points-two-darts');
        $earlierBust = $this->createUser('points-earlier-bust');
        $onlyBust = $this->createUser('points-only-bust');

        $this->createThrow($game, $round1, $twoDarts, 1, 60, 60);
        $this->createThrow($game, $round2, $twoDarts, 1, 20, 80);
        $this->createThrow($game, $round2, $twoDarts, 2, 5, 85);
        $this->createThrow($game, $round2, $earlierBust, 1, 7, 7);
        $this->createThrow($game, $round2, $earlierBust, 2, 40, 7, isBust: true);
        $this->createThrow($game, $round2, $onlyBust, 1, 40, 0, isBust: true);
        $this->em->flush();

        $snapshot = $this->repo->findCurrentRoundStateSnapshot($this->requireGameId($game), 2);

        self::assertSame([
            $twoDarts->getId() => 25,
            $earlierBust->getId() => 7,
            $onlyBust->getId() => 0,
        ], array_map(static fn (array $state): int => $state['nonBustPoints'], $snapshot));
    }

    public function testNormalizeRoundStateSnapshotRowsAcceptsLowercaseAndSnakeCaseKeys(): void
    {
        $method = new ReflectionMethod($this->repo, 'normalizeRoundStateSnapshotRows');

        /** @var array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}> $snapshot */
        $snapshot = $method->invoke($this->repo, [
            [
                'playerid' => '31',
                'throwscount' => '3',
                'lastthrownumber' => '3',
                'lastthrowvalue' => '25',
                'lastthrowbust' => false,
                'nonbustpoints' => '45',
            ],
            [
                'player_id' => '32',
                'throws_count' => '0',
                'last_throw_number' => null,
                'last_throw_value' => null,
                'last_throw_bust' => false,
                'non_bust_points' => '0',
            ],
        ]);

        self::assertSame([
            31 => [
                'throwsCount' => 3,
                'lastThrowNumber' => 3,
                'lastThrowValue' => 25,
                'lastThrowBust' => false,
                'nonBustPoints' => 45,
            ],
            32 => [
                'throwsCount' => 0,
                'lastThrowNumber' => null,
                'lastThrowValue' => null,
                'lastThrowBust' => false,
                'nonBustPoints' => 0,
            ],
        ], $snapshot);
    }

    public function testFindRoundHistoryForGameReturnsAllThrowsInGroupingOrder(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round1 = $this->createRound($game, 1, finished: true);
        $round2 = $this->createRound($game, 2);

        $playerA = $this->createUser('history-a');
        $playerB = $this->createUser('history-b');

        $this->createThrow($game, $round1, $playerA, 1, 10, 10);
        $this->createThrow($game, $round1, $playerB, 1, 20, 20);
        $this->createThrow($game, $round2, $playerA, 1, 30, 40);
        $this->createThrow($game, $round2, $playerB, 2, 40, 60);
        $this->em->flush();

        $rows = $this->repo->findRoundHistoryForGame($this->requireGameId($game));

        self::assertSame([
            [
                'playerId' => $playerA->getId(),
                'roundNumber' => 1,
                'throwNumber' => 1,
                'value' => 10,
                'isDouble' => false,
                'isTriple' => false,
                'isBust' => false,
            ],
            [
                'playerId' => $playerB->getId(),
                'roundNumber' => 1,
                'throwNumber' => 1,
                'value' => 20,
                'isDouble' => false,
                'isTriple' => false,
                'isBust' => false,
            ],
            [
                'playerId' => $playerA->getId(),
                'roundNumber' => 2,
                'throwNumber' => 1,
                'value' => 30,
                'isDouble' => false,
                'isTriple' => false,
                'isBust' => false,
            ],
            [
                'playerId' => $playerB->getId(),
                'roundNumber' => 2,
                'throwNumber' => 2,
                'value' => 40,
                'isDouble' => false,
                'isTriple' => false,
                'isBust' => false,
            ],
        ], $rows);
    }

    public function testFindRoundHistoryForGameHydratesTheThrowFlagsAsBooleans(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round = $this->createRound($game, 1);
        $player = $this->createUser('history-flags');

        $this->createThrow($game, $round, $player, 1, 20, 261)->setIsDouble(true);
        $this->createThrow($game, $round, $player, 2, 19, 204)->setIsTriple(true);
        $this->createThrow($game, $round, $player, 3, 60, 204, isBust: true);
        $this->em->flush();

        $rows = $this->repo->findRoundHistoryForGame((int) $game->getGameId());

        self::assertSame([
            [
                'playerId' => $player->getId(),
                'roundNumber' => 1,
                'throwNumber' => 1,
                'value' => 20,
                'isDouble' => true,
                'isTriple' => false,
                'isBust' => false,
            ],
            [
                'playerId' => $player->getId(),
                'roundNumber' => 1,
                'throwNumber' => 2,
                'value' => 19,
                'isDouble' => false,
                'isTriple' => true,
                'isBust' => false,
            ],
            [
                'playerId' => $player->getId(),
                'roundNumber' => 1,
                'throwNumber' => 3,
                'value' => 60,
                'isDouble' => false,
                'isTriple' => false,
                'isBust' => true,
            ],
        ], $rows);
    }

    public function testFindRoundAndLatestThrowsForGameSkipsEarlierRoundsButKeepsEachPlayersLatestThrow(): void
    {
        $game = $this->createGame(GameStatus::Started);
        $round1 = $this->createRound($game, 1, finished: true);
        $round2 = $this->createRound($game, 2, finished: true);
        $round3 = $this->createRound($game, 3);
        $playerA = $this->createUser('ack-a');
        $playerB = $this->createUser('ack-b');

        $this->createThrow($game, $round1, $playerA, 1, 20, 281);
        $this->createThrow($game, $round1, $playerB, 1, 20, 281);
        $this->createThrow($game, $round2, $playerA, 1, 60, 221);
        $this->createThrow($game, $round2, $playerB, 1, 20, 261);
        $this->createThrow($game, $round2, $playerB, 2, 60, 261, isBust: true);
        $this->createThrow($game, $round3, $playerA, 1, 5, 216);
        $this->createThrow($game, $round3, $playerA, 2, 1, 215);
        $this->em->flush();

        $history = $this->repo->findRoundHistoryForGame((int) $game->getGameId());
        $latestRowPerPlayer = [];
        foreach ($history as $index => $row) {
            $latestRowPerPlayer[$row['playerId']] = $index;
        }
        $expected = array_values(array_filter(
            $history,
            static fn (array $row, int $index): bool => 3 === $row['roundNumber'] || in_array($index, $latestRowPerPlayer, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        $rows = $this->repo->findRoundAndLatestThrowsForGame((int) $game->getGameId(), 3);

        self::assertSame($expected, $rows);
        self::assertSame([[$playerB->getId(), 2, 2, true], [$playerA->getId(), 3, 1, false], [$playerA->getId(), 3, 2, false]], array_map(
            static fn (array $row): array => [$row['playerId'], $row['roundNumber'], $row['throwNumber'], $row['isBust']],
            $rows,
        ));
    }

    private function createGame(GameStatus $status): Game
    {
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStatus($status);

        $this->em->persist($game);

        return $game;
    }

    private function createRound(Game $game, int $roundNumber, bool $finished = false): Round
    {
        $round = new Round()
            ->setGame($game)
            ->setRoundNumber($roundNumber)
            ->setStartedAt(new DateTimeImmutable('-1 minute'));

        if ($finished) {
            $round->setFinishedAt(new DateTimeImmutable());
        }

        $this->em->persist($round);

        return $round;
    }

    private function createUser(string $username): User
    {
        $user = new User()
            ->setUsername($username)
            ->setEmail($username.'@test.dev')
            ->setPassword('secret');

        $this->em->persist($user);

        return $user;
    }

    private function createThrow(
        Game $game,
        Round $round,
        User $player,
        int $throwNumber,
        int $value,
        int $score,
        bool $isBust = false
    ): RoundThrows {
        $throw = new RoundThrows()
            ->setGame($game)
            ->setRound($round)
            ->setPlayer($player)
            ->setThrowNumber($throwNumber)
            ->setValue($value)
            ->setIsBust($isBust)
            ->setScore($score)
            ->setTimestamp(new DateTimeImmutable());

        $this->em->persist($throw);

        return $throw;
    }

    private function requireGameId(Game $game): int
    {
        $id = $game->getGameId();
        self::assertNotNull($id);

        return $id;
    }

    private function requireUserId(User $user): int
    {
        $id = $user->getId();
        self::assertNotNull($id);

        return $id;
    }
}
