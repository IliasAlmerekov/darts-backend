<?php

declare(strict_types=1);

namespace App\Service\Game;

use App\Dto\GameResponseDto;
use App\Dto\PlayerResponseDto;
use App\Dto\ScoreboardDeltaDto;
use App\Dto\ScoreboardPlayerDeltaDto;
use App\Dto\ThrowAckDto;
use App\Dto\ThrowDeltaDto;
use App\Dto\ThrowResponseDto;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Entity\RoundThrows;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Exception\Game\GameIdMissingException;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\RoundThrowsRepositoryInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Override;

/**
 * This class is responsible for creating GameResponseDto objects from Game entities.
 *
 * @phpstan-type RoundStateSnapshot array<int, array{throwsCount:int,lastThrowNumber:int|null,lastThrowValue:int|null,lastThrowBust:bool,nonBustPoints:int}>
 */
final readonly class GameStateReader implements GameStateReaderInterface
{
    public function __construct(
        private GamePlayersRepositoryInterface $gamePlayersRepository,
        private RoundThrowsRepositoryInterface $roundThrowsRepository,
        private GameStateVersionServiceInterface $gameStateVersionService,
    ) {
    }

    #[Override]
    public function createGameDto(Game $game): GameResponseDto
    {
        return $this->buildGameDto($game, $this->roundThrowsRepository->findRoundHistoryForGame($this->gameId($game)));
    }

    #[Override]
    public function stateVersion(Game $game, ?int $latestThrowId = null): string
    {
        return $this->gameStateVersionService->buildStateVersion($game, $latestThrowId);
    }

    #[Override]
    public function buildThrowAck(Game $game, ?RoundThrows $throw): ThrowAckDto
    {
        $state = $this->createAckState($game);

        return new ThrowAckDto(
            success: true,
            gameId: $state->id,
            stateVersion: $this->stateVersion($game, $throw?->getThrowId()),
            throw: $this->throwDelta($throw, $state),
            scoreboardDelta: $this->scoreboard($state),
            serverTs: new DateTimeImmutable()->format(DateTimeInterface::ATOM),
        );
    }

    #[Override]
    public function buildUndoAck(Game $game, ?RoundThrows $throw): UndoAckDto
    {
        $state = $this->createAckState($game);

        return new UndoAckDto(
            success: true,
            gameId: $state->id,
            stateVersion: $this->stateVersion($game),
            undoneThrow: $this->throwDelta($throw, $state),
            scoreboardDelta: $this->scoreboard($state),
            serverTs: new DateTimeImmutable()->format(DateTimeInterface::ATOM),
        );
    }

    /**
     * The state the acks read: the current round and each player's latest throw decide isActive and
     * isBust, so the earlier rounds stay unread and the roundHistory of this state is incomplete.
     */
    private function createAckState(Game $game): GameResponseDto
    {
        return $this->buildGameDto($game, $this->roundThrowsRepository->findRoundAndLatestThrowsForGame($this->gameId($game), $game->getRound() ?? 1));
    }

    private function gameId(Game $game): int
    {
        return $game->getGameId() ?? throw new GameIdMissingException();
    }

    /**
     * @param array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $throwRows
     */
    private function buildGameDto(Game $game, array $throwRows): GameResponseDto
    {
        $gameId = $this->gameId($game);
        $currentRoundNumber = $game->getRound() ?? 1;
        $gamePlayers = $this->gamePlayersRepository->findGameStatePlayersByGameId($gameId);
        $batchedThrowData = $this->groupThrowRows($throwRows, $currentRoundNumber);
        $calculatedActivePlayerId = $this->resolveActivePlayerFromData($game, $gamePlayers, $batchedThrowData['currentRoundByPlayer']);

        $playerDtos = [];
        $currentThrowCountForActivePlayer = 0;
        foreach ($gamePlayers as $gamePlayer) {
            $playerDto = $this->buildPlayerDto($game, $gamePlayer, $batchedThrowData, $calculatedActivePlayerId);
            if ($playerDto->isActive) {
                $currentThrowCountForActivePlayer = $playerDto->throwsInCurrentRound;
            }
            $playerDtos[] = $playerDto;
        }

        return new GameResponseDto(
            id: $gameId,
            status: $game->getStatus()->value,
            currentRound: $currentRoundNumber,
            activePlayerId: $calculatedActivePlayerId,
            currentThrowCount: $currentThrowCountForActivePlayer,
            players: $playerDtos,
            winnerId: $game->getWinner()?->getId(),
            settings: [
                'startScore' => $game->getStartScore(),
                'doubleOut' => $game->isDoubleOut(),
                'tripleOut' => $game->isTripleOut(),
            ],
        );
    }

    /**
     * @param array{playerId:int,name:string,position:int|null,placement:int|null,score:int|null,isGuest:bool} $gamePlayer
     * @param array{
     *     currentRoundByPlayer: array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>>,
     *     historyByPlayerAndRound: array<int, array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>>>,
     *     latestByPlayer: array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     * } $batchedThrowData
     */
    private function buildPlayerDto(Game $game, array $gamePlayer, array $batchedThrowData, ?int $activePlayerId): PlayerResponseDto
    {
        $userId = $gamePlayer['playerId'];
        $currentRoundThrowEntities = $batchedThrowData['currentRoundByPlayer'][$userId] ?? [];
        $playerScore = $gamePlayer['score'] ?? $game->getStartScore();
        $isPlayerActive = $playerScore > 0;
        $throwsThisRound = $isPlayerActive ? count($currentRoundThrowEntities) : 0;
        $currentRoundThrows = $isPlayerActive ? $this->buildThrowDtos($currentRoundThrowEntities) : [];
        $isBust = $this->resolvePlayerBust($isPlayerActive, $currentRoundThrowEntities, $userId, $activePlayerId, $batchedThrowData['latestByPlayer']);
        $roundHistory = $this->buildRoundHistory($batchedThrowData['historyByPlayerAndRound'][$userId] ?? []);

        return new PlayerResponseDto([
            'id' => $userId,
            'name' => $gamePlayer['name'],
            'score' => $playerScore,
            'isActive' => $userId === $activePlayerId,
            'isBust' => $isBust,
            'position' => $gamePlayer['position'],
            'placement' => $gamePlayer['placement'],
            'throwsInCurrentRound' => $throwsThisRound,
            'currentRoundThrows' => $currentRoundThrows,
            'roundHistory' => $roundHistory,
            'isGuest' => $gamePlayer['isGuest'],
        ]);
    }

    /**
     * @param list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>       $currentRoundThrowEntities
     * @param array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $latestByPlayer
     */
    private function resolvePlayerBust(
        bool $isPlayerActive,
        array $currentRoundThrowEntities,
        int $userId,
        ?int $activePlayerId,
        array $latestByPlayer,
    ): bool {
        if (!$isPlayerActive) {
            return false;
        }
        $lastThrow = end($currentRoundThrowEntities);
        if (false !== $lastThrow) {
            return $lastThrow['isBust'];
        }
        // If the current round has no throws or its entity does not exist yet, use the player's
        // last throw overall. This lets the client show the last bust status after a bust
        // or a round change.
        if ($userId !== $activePlayerId) {
            return $latestByPlayer[$userId]['isBust'] ?? false;
        }

        return false;
    }

    /**
     * @param list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $throwEntities
     *
     * @return list<ThrowResponseDto>
     */
    private function buildThrowDtos(array $throwEntities): array
    {
        $dtos = [];
        foreach ($throwEntities as $throw) {
            $dtos[] = $this->createThrowDto($throw);
        }

        return $dtos;
    }

    /**
     * @param array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>> $historyByRound
     *
     * @return list<array{round: int, throws: list<ThrowResponseDto>}>
     */
    private function buildRoundHistory(array $historyByRound): array
    {
        $roundHistory = [];
        foreach ($historyByRound as $roundNumber => $roundThrowEntities) {
            $throwsForRound = $this->buildThrowDtos($roundThrowEntities);
            if ([] !== $throwsForRound) {
                $roundHistory[] = [
                    'round' => $roundNumber,
                    'throws' => $throwsForRound,
                ];
            }
        }

        return $roundHistory;
    }

    private function scoreboard(GameResponseDto $state): ScoreboardDeltaDto
    {
        $players = [];
        foreach ($state->players as $player) {
            $players[] = new ScoreboardPlayerDeltaDto(
                playerId: $player->id,
                name: $player->name,
                score: $player->score,
                position: $player->position,
                placement: $player->placement,
                isActive: $player->isActive,
                isGuest: $player->isGuest,
                isBust: $player->isBust,
            );
        }

        return new ScoreboardDeltaDto(changedPlayers: $players, winnerId: $state->winnerId, status: $state->status, currentRound: $state->currentRound);
    }

    private function throwDelta(?RoundThrows $throw, GameResponseDto $state): ?ThrowDeltaDto
    {
        if (!$throw instanceof RoundThrows) {
            return null;
        }
        $player = $throw->getPlayer();
        $playerId = $player?->getId() ?? 0;
        $name = $player instanceof User ? PlayerDisplayName::forUser($player) : '';
        foreach ($state->players as $seat) {
            if ($seat->id === $playerId) {
                $name = $seat->name;
                break;
            }
        }
        $timestamp = $throw->getTimestamp();

        return new ThrowDeltaDto(
            id: $throw->getThrowId() ?? 0,
            playerId: $playerId,
            playerName: $name,
            value: DartThrow::baseValue($throw->getValue() ?? 0, $throw->isDouble(), $throw->isTriple()),
            isDouble: $throw->isDouble(),
            isTriple: $throw->isTriple(),
            isBust: $throw->isBust(),
            score: $throw->getScore() ?? 0,
            roundNumber: $throw->getRound()?->getRoundNumber() ?? 0,
            timestamp: $timestamp instanceof DateTimeInterface ? $timestamp->format(DateTimeInterface::ATOM) : new DateTimeImmutable()->format(DateTimeInterface::ATOM),
        );
    }

    /**
     * @param array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}> $throwRows
     *
     * @return array{
     *     currentRoundByPlayer: array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>>,
     *     historyByPlayerAndRound: array<int, array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>>>,
     *     latestByPlayer: array<int, array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>
     * }
     */
    private function groupThrowRows(array $throwRows, int $currentRoundNumber): array
    {
        $currentRoundByPlayer = [];
        $historyByPlayerAndRound = [];
        $latestByPlayer = [];

        foreach ($throwRows as $throwRow) {
            $playerId = $throwRow['playerId'];
            $roundNumber = $throwRow['roundNumber'];

            $historyByPlayerAndRound[$playerId][$roundNumber][] = $throwRow;
            $latestByPlayer[$playerId] = $throwRow;

            if ($roundNumber === $currentRoundNumber) {
                $currentRoundByPlayer[$playerId][] = $throwRow;
            }
        }

        return [
            'currentRoundByPlayer' => $currentRoundByPlayer,
            'historyByPlayerAndRound' => $historyByPlayerAndRound,
            'latestByPlayer' => $latestByPlayer,
        ];
    }

    /**
     * @param array<int, array{playerId:int,name:string,position:int|null,placement:int|null,score:int|null,isGuest:bool}>            $gamePlayers
     * @param array<int, list<array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool}>> $currentRoundThrowsByPlayer
     */
    private function resolveActivePlayerFromData(Game $game, array $gamePlayers, array $currentRoundThrowsByPlayer): ?int
    {
        if (GameStatus::Started !== $game->getStatus()) {
            return null;
        }
        $snapshot = [];
        foreach ($currentRoundThrowsByPlayer as $playerId => $throws) {
            foreach ($throws as $throw) {
                $snapshot = TurnOrder::recordThrow($snapshot, $playerId, $throw['throwNumber'], $throw['value'], $throw['isBust']);
            }
        }
        $seats = [];
        foreach ($gamePlayers as $seat) {
            $seats[] = ['playerId' => $seat['playerId'], 'score' => $seat['score'] ?? $game->getStartScore()];
        }

        return TurnOrder::activePlayerIdFromSeats($seats, $snapshot);
    }

    /**
     * @param array{playerId:int,roundNumber:int,throwNumber:int,value:int,isDouble:bool,isTriple:bool,isBust:bool} $throw
     */
    private function createThrowDto(array $throw): ThrowResponseDto
    {
        return new ThrowResponseDto(
            value: DartThrow::baseValue($throw['value'], $throw['isDouble'], $throw['isTriple']),
            isDouble: $throw['isDouble'],
            isTriple: $throw['isTriple'],
            isBust: $throw['isBust'],
        );
    }
}
