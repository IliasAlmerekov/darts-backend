<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Entity\GamePlayers;
use App\Exception\Game\InvalidPlayerOrderException;

/**
 * Validates and resolves a complete player position order for a game's seats.
 */
final class PlayerOrderRule
{
    /**
     * @param list<array{playerId?:mixed, position?:mixed}> $positions
     *
     * @return array<int, int>
     *
     * @throws InvalidPlayerOrderException
     */
    public static function extractUniqueEntries(array $positions): array
    {
        $entries = [];
        $seenPositions = [];
        foreach ($positions as $orderItem) {
            $playerId = $orderItem['playerId'] ?? null;
            $position = $orderItem['position'] ?? null;
            if (!is_int($playerId) || !is_int($position)) {
                continue;
            }
            if (isset($entries[$playerId])) {
                throw new InvalidPlayerOrderException(sprintf('Duplicate playerId in positions payload: %d.', $playerId));
            }
            if (isset($seenPositions[$position])) {
                throw new InvalidPlayerOrderException(sprintf('Duplicate position in positions payload: %d.', $position));
            }
            $entries[$playerId] = $position;
            $seenPositions[$position] = true;
        }

        return $entries;
    }

    /**
     * @param list<GamePlayers> $gamePlayers
     * @param array<int, int>   $entries
     *
     * @return array<int, int> Map of playerId => validated position
     *
     * @throws InvalidPlayerOrderException
     */
    public static function resolveUpdates(array $gamePlayers, array $entries): array
    {
        $playersById = self::indexPlayersById($gamePlayers);
        $updates = self::mapUpdatesForKnownPlayers($entries, $playersById);

        if (count($updates) !== count($playersById)) {
            throw new InvalidPlayerOrderException('Player order update must include all players in the game.');
        }

        self::assertContiguousPositions(array_values($updates));

        return $updates;
    }

    /**
     * @param list<GamePlayers> $gamePlayers
     *
     * @return array<int, GamePlayers>
     */
    private static function indexPlayersById(array $gamePlayers): array
    {
        $playersById = [];
        foreach ($gamePlayers as $gamePlayer) {
            $playerId = $gamePlayer->getPlayer()?->getId();
            if (null !== $playerId) {
                $playersById[$playerId] = $gamePlayer;
            }
        }

        return $playersById;
    }

    /**
     * @param array<int, int>         $entries
     * @param array<int, GamePlayers> $playersById
     *
     * @return array<int, int>
     */
    private static function mapUpdatesForKnownPlayers(array $entries, array $playersById): array
    {
        foreach (array_keys($entries) as $playerId) {
            if (!isset($playersById[$playerId])) {
                throw new InvalidPlayerOrderException(sprintf('Player %d is not part of the game.', $playerId));
            }
        }

        return $entries;
    }

    /**
     * @param list<int> $providedPositions
     */
    private static function assertContiguousPositions(array $providedPositions): void
    {
        if ([] === $providedPositions) {
            return;
        }
        sort($providedPositions);
        $minPosition = $providedPositions[0];
        if (0 !== $minPosition && 1 !== $minPosition) {
            throw new InvalidPlayerOrderException('Positions must start with 0 or 1 and be contiguous.');
        }

        $expectedPositions = range($minPosition, $minPosition + count($providedPositions) - 1);
        if ($providedPositions !== $expectedPositions) {
            throw new InvalidPlayerOrderException('Positions must be contiguous without gaps.');
        }
    }
}
