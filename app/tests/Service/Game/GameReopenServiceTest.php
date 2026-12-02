<?php
/**
 * This file is part of the darts backend.
 *
 * @license Proprietary
 */

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Exception\Game\GameReopenNotAllowedException;
use App\Repository\GameRepositoryInterface;
use App\Repository\RoundThrowsRepositoryInterface;
use App\Service\Game\FinishedGameTransition;
use App\Service\Game\GameReopenService;
use App\Tests\Support\LockedGameTransactionFake;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class GameReopenServiceTest extends TestCase
{
    public function testReopenKeepsPlacementAndWinWhenTheWinnerHasCheckedOut(): void
    {
        $winner = new User()->setUsername('winner');
        $finishedPlayer = new GamePlayers()
            ->setPlayer($winner)
            ->setScore(0)
            ->setPosition(2)
            ->setPlacement(1)
            ->setIsWinner(true);
        $activePlayer = new GamePlayers()
            ->setPlayer(new User()->setUsername('active'))
            ->setScore(20)
            ->setPosition(1)
            ->setPlacement(2)
            ->setIsWinner(false);

        $game = new Game()
            ->setGameId(7)
            ->setStatus(GameStatus::Finished)
            ->setFinishedAt(new DateTimeImmutable())
            ->setWinner($winner)
            ->addGamePlayer($finishedPlayer)
            ->addGamePlayer($activePlayer);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');

        $gameRepository = $this->createMock(GameRepositoryInterface::class);
        $gameRepository->expects(self::once())->method('abortStartedGames')->with($game->getGameId());
        $gameRepository->method('findHighestGameId')->willReturn(7);

        $service = new GameReopenService($entityManager, new FinishedGameTransition($gameRepository), $lockedGame = new LockedGameTransactionFake($game), $this->createStub(RoundThrowsRepositoryInterface::class));

        $service->reopen($game);

        self::assertSame(['runWithRetry'], $lockedGame->calls);
        self::assertSame(GameStatus::Started, $game->getStatus());
        self::assertNull($game->getFinishedAt());
        self::assertSame($winner, $game->getWinner());
        self::assertTrue($finishedPlayer->isWinner());
        self::assertFalse((bool) $activePlayer->isWinner());
        self::assertSame(1, $finishedPlayer->getPlacement());
        self::assertNull($activePlayer->getPlacement());
        // The positions are the turn order and stay as they were.
        self::assertSame(2, $finishedPlayer->getPosition());
        self::assertSame(1, $activePlayer->getPosition());
    }

    public function testReopenClearsWinAndPlacementsOfSeatsWithScoreLeft(): void
    {
        $winner = new User()->setUsername('winner');
        $winningSeat = new GamePlayers()->setPlayer($winner)->setScore(20)->setPosition(1)->setPlacement(1)->setIsWinner(true);
        $otherSeat = new GamePlayers()->setPlayer(new User()->setUsername('other'))->setScore(90)->setPosition(2)->setPlacement(2)->setIsWinner(false);
        $game = new Game()
            ->setGameId(7)
            ->setStatus(GameStatus::Finished)
            ->setFinishedAt(new DateTimeImmutable())
            ->setWinner($winner)
            ->addGamePlayer($winningSeat)
            ->addGamePlayer($otherSeat);

        $gameRepository = $this->createStub(GameRepositoryInterface::class);
        $gameRepository->method('findHighestGameId')->willReturn(7);
        $service = new GameReopenService($this->createStub(EntityManagerInterface::class), new FinishedGameTransition($gameRepository), new LockedGameTransactionFake($game), $this->createStub(RoundThrowsRepositoryInterface::class));

        $service->reopen($game);

        self::assertNull($game->getWinner());
        self::assertFalse((bool) $winningSeat->isWinner());
        self::assertNull($winningSeat->getPlacement());
        self::assertNull($otherSeat->getPlacement());
        self::assertSame([1, 2], [$winningSeat->getPosition(), $otherSeat->getPosition()]);
    }

    public function testReopenStartedGameIsNoop(): void
    {
        $game = new Game()
            ->setGameId(7)
            ->setStatus(GameStatus::Started);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $gameRepository = $this->createMock(GameRepositoryInterface::class);
        $gameRepository->expects(self::never())->method('abortStartedGames');

        $service = new GameReopenService($entityManager, new FinishedGameTransition($gameRepository), new LockedGameTransactionFake($game), $this->createStub(RoundThrowsRepositoryInterface::class));

        $service->reopen($game);

        self::assertSame(GameStatus::Started, $game->getStatus());
    }

    public function testReopenThrowsForLobbyGame(): void
    {
        $game = new Game()
            ->setGameId(7)
            ->setStatus(GameStatus::Lobby);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $gameRepository = $this->createStub(GameRepositoryInterface::class);
        $service = new GameReopenService($entityManager, new FinishedGameTransition($gameRepository), new LockedGameTransactionFake($game), $this->createStub(RoundThrowsRepositoryInterface::class));

        $this->expectException(GameReopenNotAllowedException::class);
        $service->reopen($game);
    }
}
