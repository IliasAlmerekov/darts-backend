<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;

/**
 * @phpstan-immutable
 * A player's own statistics. gamesPlayed and scoreAverage are computed like their row in
 * GET /api/players/stats; the rest comes from their throws in the same games.
 * Percentages run from 0 to 100, rounded to one decimal.
 *
 * @serialized
 */
final readonly class PlayerProfileStatsDto
{
    public int $gamesPlayed;

    #[OA\Property(description: 'Drei-Dart-Durchschnitt über alle Aufnahmen der gezählten Spiele; `null` ohne gezählte Spiele.')]
    public ?float $scoreAverage;

    #[OA\Property(description: 'Gezählte Spiele mit Platzierung 1.')]
    public int $wins;

    #[OA\Property(description: 'Siege pro 100 gezählte Spiele; `null` ohne gezählte Spiele.', minimum: 0, maximum: 100)]
    public ?float $winRate;

    #[OA\Property(description: 'Checkout-Treffer pro 100 Checkout-Versuche, über alle Out-Regeln; `null` ohne Versuche.', minimum: 0, maximum: 100)]
    public ?float $checkoutRate;

    #[OA\Property(description: 'Darts, die das Spiel für den Spieler beendet haben.')]
    public int $checkoutHits;

    #[OA\Property(description: 'Darts, geworfen bei einem Rest, den ein Dart nach der Out-Regel des Spiels auschecken kann; Busts eingeschlossen.')]
    public int $checkoutAttempts;

    /** @var list<PlayerProfileFieldHitsDto> */
    #[OA\Property(description: 'Immer 62 Einträge, einer pro Board-Feld, in der Reihenfolge `S1`, `D1`, `T1` bis `S20`, `D20`, `T20`, `BULL`, `BULLSEYE`. Single, Double und Triple zählen getrennt, Busts zählen mit, Fehlwürfe nicht.', maxItems: 62, minItems: 62)]
    public array $hitDistribution;

    public PlayerProfileHitDistributionByOutRuleDto $hitDistributionByOutRule;

    #[OA\Property(description: 'Segment mit den meisten Treffern, bei Gleichstand das höhere; `null` ohne Treffer.')]
    public ?PlayerProfileMostHitSegmentDto $mostHitSegment;

    /** @var list<PlayerProfileDoubleDto> */
    #[OA\Property(description: 'Nur Double-Out-Spiele: höchstens 3 Doubles mit mindestens einem Checkout, nach Treffern, dann Trefferquote, dann höherem Double.', maxItems: 3)]
    public array $favoriteDoubles;

    #[OA\Property(description: 'Höchstes Finish über alle Out-Regeln, bei Gleichstand das mit weniger Darts, dann das frühere; `null` ohne Finish.')]
    public ?PlayerProfileFinishDto $highestFinish;

    /**
     * @param array{
     *     gamesPlayed: int,
     *     scoreAverage: float|null,
     *     wins: int,
     *     winRate: float|null,
     *     checkoutRate: float|null,
     *     checkoutHits: int,
     *     checkoutAttempts: int,
     *     hitDistribution: list<PlayerProfileFieldHitsDto>,
     *     hitDistributionByOutRule: PlayerProfileHitDistributionByOutRuleDto,
     *     mostHitSegment: PlayerProfileMostHitSegmentDto|null,
     *     favoriteDoubles: list<PlayerProfileDoubleDto>,
     *     highestFinish: PlayerProfileFinishDto|null,
     * } $stats
     */
    public function __construct(array $stats)
    {
        $this->gamesPlayed = $stats['gamesPlayed'];
        $this->scoreAverage = $stats['scoreAverage'];
        $this->wins = $stats['wins'];
        $this->winRate = $stats['winRate'];
        $this->checkoutRate = $stats['checkoutRate'];
        $this->checkoutHits = $stats['checkoutHits'];
        $this->checkoutAttempts = $stats['checkoutAttempts'];
        $this->hitDistribution = $stats['hitDistribution'];
        $this->hitDistributionByOutRule = $stats['hitDistributionByOutRule'];
        $this->mostHitSegment = $stats['mostHitSegment'];
        $this->favoriteDoubles = $stats['favoriteDoubles'];
        $this->highestFinish = $stats['highestFinish'];
    }
}
