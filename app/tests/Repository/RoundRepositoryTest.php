<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Game;
use App\Entity\Round;
use App\Enum\GameStatus;
use App\Repository\RoundRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RoundRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private RoundRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(RoundRepository::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->entityManager->close();
    }

    public function testExistsForGame(): void
    {
        $game = $this->createGame();
        $this->entityManager->flush();
        $gameId = $game->getGameId();
        self::assertNotNull($gameId);

        self::assertFalse($this->repository->existsForGame($gameId));

        $this->createRound($game, roundNumber: 1, finished: false);
        $this->entityManager->flush();

        self::assertTrue($this->repository->existsForGame($gameId));
    }

    private function createGame(): Game
    {
        $game = new Game()
            ->setDate(new DateTimeImmutable())
            ->setStatus(GameStatus::Started);

        $this->entityManager->persist($game);

        return $game;
    }

    private function createRound(Game $game, int $roundNumber, bool $finished): Round
    {
        $round = new Round()
            ->setGame($game)
            ->setRoundNumber($roundNumber)
            ->setStartedAt(new DateTimeImmutable('-5 minutes'));

        if ($finished) {
            $round->setFinishedAt(new DateTimeImmutable());
        }

        $this->entityManager->persist($round);

        return $round;
    }
}
