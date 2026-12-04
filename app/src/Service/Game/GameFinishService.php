<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\GameSummaryFinishedPlayerDto;
use App\Dto\GameSummaryResponseDto;
use App\Dto\GameSummaryWinnerDto;
use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Exception\Game\GameFinishNotAllowedException;
use App\Exception\Game\GameNotFinishedException;
use App\Exception\Game\GameNotFoundException;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\PlayerStatisticsRepositoryInterface;
use App\Service\Security\GameAccessServiceInterface;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Override;

/**
 * Service to handle finishing games.
 * This class is responsible for updating the game status and recalculating the positions of the players.
 */
final readonly class GameFinishService implements GameFinishServiceInterface
{
    public function __construct(private GamePlayersRepositoryInterface $gamePlayersRepository, private PlayerStatisticsRepositoryInterface $playerStatisticsRepository, private GameAccessServiceInterface $gameAccessService, private LockedGameTransactionInterface $lockedGameTransaction)
    {
    }

    #[Override]
    public function recordCheckout(Game $game, GamePlayers $seat): void
    {
        if (ParticipantResult::recordCheckout($game, $seat)) {
            $game->setStatus(GameStatus::Finished);
            $game->setFinishedAt(new DateTimeImmutable());
            ParticipantResult::rankFinishedGame($game);
        }
    }

    #[Override]
    public function finishGame(Game $game, ?DateTimeInterface $finishedAt = null): GameSummaryResponseDto
    {
        $timestamp = match (true) {
            $finishedAt instanceof DateTimeImmutable => $finishedAt,
            $finishedAt instanceof DateTime => DateTimeImmutable::createFromInterface($finishedAt),
            default => new DateTimeImmutable(),
        };
        // The route loaded the game before this transaction: rank the committed scores, not that snapshot.
        $gameId = $game->getGameId() ?? throw new GameNotFoundException();

        return $this->lockedGameTransaction->run($gameId, function (Game $game) use ($timestamp): GameSummaryResponseDto {
            $status = $game->getStatus();
            if (!$status->canFinish()) {
                throw new GameFinishNotAllowedException($status);
            }

            // A repeated finish leaves the game unchanged: same finishedAt, same placements.
            if (GameStatus::Finished === $status) {
                return $this->buildGameSummary($game);
            }

            $game->setStatus(GameStatus::Finished);
            $game->setFinishedAt($timestamp);
            ParticipantResult::rankFinishedGame($game);

            // Built under the lock too, so a parallel undo or reopen cannot leak into the response.
            return $this->buildGameSummary($game);
        });
    }

    #[Override]
    public function getGameSummary(Game $game): GameSummaryResponseDto
    {
        $this->gameAccessService->assertAdmin();
        if (GameStatus::Finished !== $game->getStatus()) {
            throw new GameNotFinishedException($game->getStatus());
        }

        return $this->buildGameSummary($game);
    }

    /**
     * @return list<array{
     *     playerId:int|null,
     *     username:string|null,
     *     position:int|null,
     *     placement:int|null,
     *     roundsPlayed:int,
     *     roundAverage:float
     * }>
     */
    #[Override]
    public function buildFinishedPlayersList(int $gameId): array
    {
        return $this->finishedPlayersOf($gameId, $this->gamePlayersRepository->findByGameId($gameId));
    }

    /**
     * @param array<GamePlayers> $players
     *
     * @return list<array{
     *     playerId:int|null,
     *     username:string|null,
     *     position:int|null,
     *     placement:int|null,
     *     roundsPlayed:int,
     *     roundAverage:float
     * }>
     */
    private function finishedPlayersOf(int $gameId, array $players): array
    {
        $totals = $this->playerStatisticsRepository->getParticipantTotalsForGames([$gameId])[$gameId] ?? [];
        usort($players, ParticipantResult::compareByPlacement(...));
        $result = [];
        foreach ($players as $player) {
            $user = $player->getPlayer();
            $playerId = $user?->getId();
            $ownTotals = null !== $playerId ? ($totals[$playerId] ?? null) : null;
            $result[] = [
                'playerId' => $playerId,
                'username' => ParticipantResult::displayName($player),
                'position' => $player->getPosition(),
                'placement' => $player->getPlacement(),
                'roundsPlayed' => $ownTotals?->turns ?? 0,
                'roundAverage' => ParticipantResult::threeDartAverage($ownTotals),
            ];
        }

        return $result;
    }

    private function buildGameSummary(Game $game): GameSummaryResponseDto
    {
        $gameId = (int) $game->getGameId();
        $players = $this->gamePlayersRepository->findByGameId($gameId);
        $finishedPlayers = $this->finishedPlayersOf($gameId, $players);
        $winner = $this->resolveWinner($game, $players);
        $winnerId = $winner?->getId();
        $winnerRounds = 0;
        $winnerAverage = 0.0;
        $winnerName = null;

        if (null !== $winnerId) {
            foreach ($finishedPlayers as $finishedPlayer) {
                if ($finishedPlayer['playerId'] === $winnerId) {
                    $winnerRounds = $finishedPlayer['roundsPlayed'];
                    $winnerAverage = $finishedPlayer['roundAverage'];
                    $winnerName = $finishedPlayer['username'];

                    break;
                }
            }
        }

        return new GameSummaryResponseDto(
            gameId: $gameId,
            finishedAt: $game->getFinishedAt()?->format(DateTimeInterface::ATOM),
            winner: null !== $winnerId ? new GameSummaryWinnerDto($winnerId, $winnerName) : null,
            winnerRoundsPlayed: $winnerRounds,
            winnerRoundAverage: $winnerAverage,
            finishedPlayers: $this->createFinishedPlayerDtos($finishedPlayers),
        );
    }

    /**
     * @param array<GamePlayers> $players
     */
    private function resolveWinner(Game $game, array $players): ?User
    {
        $winner = $game->getWinner();
        if ($winner instanceof User) {
            return $winner;
        }

        foreach ($players as $player) {
            if (true === $player->isWinner()) {
                return $player->getPlayer();
            }
        }

        return null;
    }

    /**
     * @param list<array{
     *     playerId:int|null,
     *     username:string|null,
     *     position:int|null,
     *     placement:int|null,
     *     roundsPlayed:int,
     *     roundAverage:float
     * }> $finishedPlayers
     *
     * @return list<GameSummaryFinishedPlayerDto>
     */
    private function createFinishedPlayerDtos(array $finishedPlayers): array
    {
        $result = [];
        foreach ($finishedPlayers as $finishedPlayer) {
            $result[] = new GameSummaryFinishedPlayerDto(
                playerId: $finishedPlayer['playerId'],
                username: $finishedPlayer['username'],
                position: $finishedPlayer['position'],
                placement: $finishedPlayer['placement'],
                roundsPlayed: $finishedPlayer['roundsPlayed'],
                roundAverage: $finishedPlayer['roundAverage'],
            );
        }

        return $result;
    }
}
