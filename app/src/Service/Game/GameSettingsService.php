<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\GameSettingsRequest;
use App\Entity\Game;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Exception\Game\ConflictingOutRulesException;
use App\Exception\Game\GameNotFoundException;
use App\Exception\Game\NoSettingsProvidedException;
use App\Exception\Game\OutRuleCannotBeChangedAfterFirstThrowException;
use App\Exception\Game\SettingsNotEditableException;
use App\Exception\Game\StartScoreCannotBeChangedAfterStartException;
use App\Repository\RoundThrowsRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Override;

/**
 * Service to update game settings in a safe way.
 */
final readonly class GameSettingsService implements GameSettingsServiceInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RoundThrowsRepositoryInterface $roundThrowsRepository,
        private LockedGameTransactionInterface $lockedGameTransaction,
    ) {
    }

    #[Override]
    public function updateSettings(Game $game, GameSettingsRequest $dto): void
    {
        // The route loaded the game before this transaction: check the committed status, not that snapshot.
        $gameId = $game->getGameId() ?? throw new GameNotFoundException();
        $this->lockedGameTransaction->run($gameId, function (Game $game) use ($dto): void {
            $this->applySettings($game, $dto);
        });
    }

    #[Override]
    public function applySettings(Game $game, GameSettingsRequest $dto): void
    {
        $this->assertEditable($game, $dto);
        $outRule = $this->resolveOutRule($game, $dto);

        if (null !== $dto->startScore) {
            $game->setStartScore($dto->startScore);
        }
        $game->setOutRule($outRule);

        $this->entityManager->flush();
    }

    private function assertEditable(Game $game, GameSettingsRequest $dto): void
    {
        $status = $game->getStatus();
        $isStarted = GameStatus::Started === $status;
        if (GameStatus::Lobby !== $status && !$isStarted) {
            throw new SettingsNotEditableException();
        }

        if (!$this->hasAnySetting($dto)) {
            throw new NoSettingsProvidedException();
        }

        if (null !== $dto->startScore && $isStarted) {
            throw new StartScoreCannotBeChangedAfterStartException();
        }

        if ($this->sendsOutRule($dto) && $isStarted && $this->roundThrowsRepository->count(['game' => $game]) > 0) {
            throw new OutRuleCannotBeChangedAfterFirstThrowException();
        }
    }

    private function hasAnySetting(GameSettingsRequest $dto): bool
    {
        return null !== $dto->startScore || $this->sendsOutRule($dto);
    }

    private function sendsOutRule(GameSettingsRequest $dto): bool
    {
        return null !== $dto->outMode || null !== $dto->doubleOut || null !== $dto->tripleOut;
    }

    private function resolveOutRule(Game $game, GameSettingsRequest $dto): OutRule
    {
        // outMode takes precedence over the flags, so a sent conflicting pair is rejected before it can hide it.
        ConflictingOutRulesException::assertCompatible(true === $dto->doubleOut, true === $dto->tripleOut);

        if (null !== $dto->outMode) {
            $doubleOut = 'doubleout' === $dto->outMode;
            $tripleOut = 'tripleout' === $dto->outMode;
        } else {
            $doubleOut = $dto->doubleOut ?? $game->isDoubleOut();
            $tripleOut = $dto->tripleOut ?? $game->isTripleOut();
        }

        ConflictingOutRulesException::assertCompatible($doubleOut, $tripleOut);

        return OutRule::fromFlags($doubleOut, $tripleOut);
    }
}
