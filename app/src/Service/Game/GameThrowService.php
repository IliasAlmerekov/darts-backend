<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\ThrowAckDto;
use App\Dto\ThrowRecordingResultDto;
use App\Dto\ThrowRequest;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\Round;
use App\Entity\RoundThrows;
use App\Enum\GameStatus;
use App\Exception\Game\GameNotFoundException;
use App\Exception\Game\GamePlayerNotActiveException;
use App\Exception\Game\GameStateVersionMismatchException;
use App\Exception\Game\GameThrowNotAllowedException;
use App\Exception\Game\PlayerAlreadyThrewThreeTimesException;
use App\Exception\Game\PlayerNotFoundInGameException;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\RoundRepositoryInterface;
use App\Repository\RoundThrowsRepositoryInterface;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Override;

/**
 * Service to handle recording of game throws.
 * This class is responsible for updating the game state and recalculating the positions of the players.
 */
final readonly class GameThrowService implements GameThrowServiceInterface
{
    public function __construct(
        private GamePlayersRepositoryInterface $gamePlayersRepository,
        private RoundRepositoryInterface $roundRepository,
        private RoundThrowsRepositoryInterface $roundThrowsRepository,
        private EntityManagerInterface $entityManager,
        private LockedGameTransactionInterface $lockedGameTransaction,
        private UndoThrowServiceInterface $undoThrowService,
        private GameFinishServiceInterface $gameFinishService,
    ) {
    }

    #[Override]
    public function recordThrowAck(int $gameId, ThrowRequest $dto, GameStateReaderInterface $reader, ?StateVersionCondition $expected = null): ThrowAckDto
    {
        return $this->lockedGameTransaction->run($gameId, function (Game $game) use ($dto, $reader, $expected): ThrowAckDto {
            $status = $game->getStatus();
            if (GameStatus::Started !== $status) {
                throw new GameThrowNotAllowedException($status);
            }
            $this->assertExpectedStateVersion($game, $reader, $expected);
            $result = $this->recordThrowUnlocked($game, $dto);

            return $reader->buildThrowAck($result->game, $result->latestThrow);
        });
    }

    #[Override]
    public function undoThrowAck(Game $game, GameStateReaderInterface $reader, ?StateVersionCondition $expected = null): UndoAckDto
    {
        $gameId = $game->getGameId() ?? throw new GameNotFoundException();

        return $this->lockedGameTransaction->run($gameId, function (Game $locked) use ($reader, $expected): UndoAckDto {
            $status = $locked->getStatus();
            if (!$status->canUndo()) {
                throw new GameThrowNotAllowedException($status);
            }
            $this->assertExpectedStateVersion($locked, $reader, $expected);
            $throw = $this->undoThrowService->undo($locked);

            return $reader->buildUndoAck($locked, $throw);
        });
    }

    /**
     * Runs under the game's row lock, so of two identical requests only the first can match.
     */
    private function assertExpectedStateVersion(Game $game, GameStateReaderInterface $reader, ?StateVersionCondition $expected): void
    {
        if (!$expected instanceof StateVersionCondition) {
            return;
        }

        $stateVersion = $reader->stateVersion($game);
        if (!$expected->matchesStrongly($stateVersion)) {
            throw new GameStateVersionMismatchException($stateVersion);
        }
    }

    private function recordThrowUnlocked(Game $game, ThrowRequest $dto): ThrowRecordingResultDto
    {
        $player = $this->gamePlayersRepository->findOneBy([
            'game' => $game->getGameId(),
            'player' => $dto->playerId,
        ]);
        if (!$player instanceof GamePlayers) {
            throw new PlayerNotFoundInGameException();
        }

        $round = $this->getCurrentRound($game);
        $requestedPlayerId = $dto->playerId;
        if (null === $requestedPlayerId) {
            throw new PlayerNotFoundInGameException();
        }
        $roundStateSnapshot = $this->loadCurrentRoundStateSnapshot($game, $round);
        $this->assertActivePlayer($game, $requestedPlayerId, $roundStateSnapshot);

        $roundState = TurnOrder::roundState($roundStateSnapshot, $requestedPlayerId);
        $playerThrowsThisRound = $roundState['throwsCount'];
        if ($playerThrowsThisRound >= 3) {
            throw new PlayerAlreadyThrewThreeTimesException();
        }

        $throwNumber = $playerThrowsThisRound + 1;
        $baseValue = $dto->value ?? 0;
        $isDouble = $dto->isDouble ?? false;
        $isTriple = $dto->isTriple ?? false;
        $currentScore = $player->getScore() ?? $game->getStartScore();
        $scoring = ThrowScoring::score($currentScore, $roundState['nonBustPoints'], $baseValue, $isDouble, $isTriple, $game->outRule());
        $finalValue = $scoring->value;
        $newScore = $scoring->score;
        $isBust = $scoring->bust;
        $roundThrow = new RoundThrows();
        $roundThrow->setGame($game);
        $roundThrow->setRound($round);
        // Not addRoundThrow(): its contains() loads the round's throws, and a new throw cannot be among them.
        $round->getRoundThrows()->add($roundThrow);
        $playerUser = $player->getPlayer() ?? throw new PlayerNotFoundInGameException();
        $roundThrow->setPlayer($playerUser);
        $roundThrow->setThrowNumber($throwNumber);
        $roundThrow->setValue($finalValue);
        $roundThrow->setIsDouble($isDouble);
        $roundThrow->setIsTriple($isTriple);
        $roundThrow->setTimestamp(new DateTime());
        $roundThrow->setIsBust($isBust);
        $roundThrow->setScore($newScore);
        $player->setScore($newScore);
        if (!$isBust) {
            // Check whether the player has won
            if (0 === $newScore) {
                $this->gameFinishService->recordCheckout($game, $player);
            }
        }

        $this->entityManager->persist($roundThrow);
        $updatedRoundStateSnapshot = TurnOrder::recordThrow($roundStateSnapshot, $requestedPlayerId, $throwNumber, $finalValue, $isBust);

        if (GameStatus::Finished === $game->getStatus()) {
            // The finishing throw closes its round; no seat throws in a next one.
            $round->setFinishedAt(new DateTime());
        } else {
            $this->maybeAdvanceRound($game, $round, $updatedRoundStateSnapshot);
        }
        $this->entityManager->flush();

        return new ThrowRecordingResultDto(
            latestThrow: $roundThrow,
            game: $game,
        );
    }

    private function getCurrentRound(Game $game): Round
    {
        $roundNumber = $game->getRound() ?? 1;
        $round = $this->roundRepository->findOneBy([
            'game' => $game,
            'roundNumber' => $roundNumber,
        ]);
        if (!$round instanceof Round) {
            $round = new Round();
            $round->setRoundNumber($roundNumber);
            $round->setGame($game);
            $round->setStartedAt(new DateTime());
            $this->entityManager->persist($round);
            $game->addRound($round);
        }

        return $round;
    }

    /**
     * @param array<int, array<string, bool|int|null>> $roundStateSnapshot
     */
    private function maybeAdvanceRound(Game $game, Round $currentRound, array $roundStateSnapshot): bool
    {
        if (!TurnOrder::isRoundComplete($game, $roundStateSnapshot)) {
            return false;
        }

        // All players have thrown 3 darts, so advance to the next round
        $currentRound->setFinishedAt(new DateTime());
        $this->entityManager->persist($game->openNextRound());

        return true;
    }

    /**
     * @param array<int, array<string, bool|int|null>> $roundStateSnapshot
     */
    private function assertActivePlayer(Game $game, int $requestedPlayerId, array $roundStateSnapshot): void
    {
        $activePlayerId = TurnOrder::activePlayerId($game, $roundStateSnapshot);
        if (null !== $activePlayerId && $activePlayerId === $requestedPlayerId) {
            return;
        }

        throw new GamePlayerNotActiveException($requestedPlayerId, $activePlayerId);
    }

    /**
     * @return array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
     */
    private function loadCurrentRoundStateSnapshot(Game $game, Round $round): array
    {
        $gameId = $game->getGameId();
        $roundNumber = $round->getRoundNumber();
        if (null === $gameId || null === $roundNumber) {
            return [];
        }

        return $this->roundThrowsRepository->findCurrentRoundStateSnapshot($gameId, $roundNumber);
    }
}
