<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\Round;
use App\Entity\RoundThrows;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Tests\Support\TestUserFactory;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/player/profile: the logged-in player's statistics and their 10 most recent finished games.
 * GET /api/player/{id}/profile: another player's Public profile, their name and the same statistics.
 */
final class PlayerProfileEndpointTest extends WebTestCase
{
    private const string USER_PREFIX = 'profile';
    private const string URI = '/api/player/profile';
    private const string PUBLIC_URI = '/api/player/%d/profile';

    public function testPlayerWithoutFinishedGameGetsEmptyProfile(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $this->createGame(GameStatus::Lobby, [$player]);
        $client->loginUser($player);

        self::assertSame([
            'stats' => [
                'gamesPlayed' => 0,
                'scoreAverage' => null,
                'wins' => 0,
                'winRate' => null,
                'checkoutRate' => null,
                'checkoutHits' => 0,
                'checkoutAttempts' => 0,
                'hitDistribution' => $this->hitDistribution(),
                'hitDistributionByOutRule' => $this->hitDistributionByOutRule(),
                'mostHitSegment' => null,
                'favoriteDoubles' => [],
                'highestFinish' => null,
            ],
            'recentGames' => [],
            'registeredAt' => null,
        ], $this->getProfile($client));
    }

    public function testReturnsTheRegistrationDateAsAtomTimestamp(): void
    {
        $client = self::createClient();
        $registeredAt = new DateTimeImmutable('2026-03-02 08:15:00');
        $player = $this->createUser('player', 'ROLE_PLAYER')->setRegisteredAt($registeredAt);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($player);

        self::assertSame($registeredAt->format(DateTimeInterface::ATOM), $this->getProfile($client)['registeredAt']);
    }

    public function testStatsEqualThePlayersRowInAdminPlayerStats(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $first = $this->createGame(GameStatus::Finished, [$player, $other]);
        $this->recordRound($first, 1, [[$player, [20, 40]], [$other, [5]]]);
        $this->recordRound($first, 2, [[$player, [30]]]);
        $second = $this->createGame(GameStatus::Finished, [$player]);
        $this->recordRound($second, 1, [[$player, [60]]]);
        $this->recordRound($second, 2, [[$player, [57]]], finished: false);

        $client->loginUser($player);
        $stats = $this->getProfile($client)['stats'];

        self::assertSame(['gamesPlayed' => 2, 'scoreAverage' => 124.2], array_intersect_key($stats, ['gamesPlayed' => 0, 'scoreAverage' => 0]));

        $client->loginUser($admin);
        $client->request(Request::METHOD_GET, '/api/players/stats?limit=100');
        self::assertResponseIsSuccessful();
        $adminStats = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($adminStats);
        $adminItems = $adminStats['items'] ?? null;
        self::assertIsArray($adminItems);
        $rows = array_values(array_filter(
            $adminItems,
            static fn (mixed $row): bool => is_array($row) && ($row['playerId'] ?? null) === $player->getId()
        ));
        self::assertCount(1, $rows);
        self::assertSame($rows[0]['gamesPlayed'] ?? null, $stats['gamesPlayed']);
        self::assertSame($rows[0]['scoreAverage'] ?? null, $stats['scoreAverage']);
    }

    /**
     * Position is the turn order, so the winner may sit anywhere; wins follow the placement.
     */
    public function testWinsFollowThePlacementNotTheSeatPosition(): void
    {
        $client = self::createClient();
        $first = $this->createUser('first', 'ROLE_PLAYER');
        $second = $this->createUser('second', 'ROLE_PLAYER');
        $game = $this->createGame(GameStatus::Finished, [$first, $second]);
        $this->recordRound($game, 1, [[$first, [20]], [$second, [60]]]);
        $this->settle($game, new DateTimeImmutable(), [[$second, 1, 0], [$first, 2, 281]]);

        $client->loginUser($second);
        $winner = $this->getProfile($client)['stats'];
        $client->loginUser($first);
        $loser = $this->getProfile($client)['stats'];

        self::assertSame([1, 100.0], [$winner['wins'], $winner['winRate']]);
        self::assertSame([0, 0.0], [$loser['wins'], $loser['winRate']]);
    }

    public function testFinishedGameListsOwnResultAndParticipantsByPlacement(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER')->setDisplayName('Ilias');
        $mia = $this->createUser('mia', 'ROLE_PLAYER')->setDisplayName('Mia');
        $tom = $this->createUser('tom', 'ROLE_PLAYER')->setDisplayName('Tom')->setIsGuest(true);
        $game = $this->createGame(GameStatus::Finished, [$player, $mia, $tom]);
        $this->recordRound($game, 1, [[$player, [20, 40]], [$mia, [60]], [$tom, [10]]]);
        $this->recordRound($game, 2, [[$player, [30]], [$mia, [100, 41]]]);
        $finishedAt = new DateTimeImmutable('2026-10-18 17:42:00');
        $this->settle($game, $finishedAt, [[$mia, 1, 0], [$player, 2, 40], [$tom, 3, 100]]);

        $client->loginUser($player);

        self::assertSame([[
            'gameId' => $game->getGameId(),
            'finishedAt' => $finishedAt->format(DateTimeInterface::ATOM),
            'placement' => 2,
            'roundAverage' => 90.0,
            'participantsCount' => 3,
            'participants' => [
                ['playerId' => $mia->getId(), 'displayName' => 'Mia', 'placement' => 1, 'isSelf' => false],
                ['playerId' => $player->getId(), 'displayName' => 'Ilias', 'placement' => 2, 'isSelf' => true],
                ['playerId' => null, 'displayName' => 'Tom', 'placement' => 3, 'isSelf' => false],
            ],
        ]], $this->getProfile($client)['recentGames']);

        $client->loginUser($admin);
        $client->request(Request::METHOD_GET, sprintf('/api/game/%d/finished', $game->getGameId()));
        self::assertResponseIsSuccessful();
        $summary = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($summary);
        $finishedPlayers = $summary['finishedPlayers'] ?? null;
        self::assertIsArray($finishedPlayers);
        $own = array_values(array_filter(
            $finishedPlayers,
            static fn (mixed $row): bool => is_array($row) && ($row['playerId'] ?? null) === $player->getId()
        ));
        self::assertCount(1, $own);
        self::assertSame(2, $own[0]['placement'] ?? null);
        self::assertSame(90.0, $own[0]['roundAverage'] ?? null);
    }

    /**
     * Double out from 160. Round 2 busts with T20 at 40, a Checkout attempt at D20 without a hit;
     * round 3 finishes 120 with T20, S20, D20. The average is 160 points over 9 darts, the bust
     * turn counted as 3 darts and 0 points.
     */
    public function testDoubleOutGamePlayedToTheEndFillsTheThrowStatistics(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $this->playGame($client, $admin, 160, 'double', $player, $other, [
            [['S20', 'MISS', 'S20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'T20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'D20']],
        ]);
        $client->loginUser($player);

        self::assertSame([
            'gamesPlayed' => 1,
            'scoreAverage' => 53.333333333333336,
            'wins' => 1,
            'winRate' => 100.0,
            'checkoutRate' => 50.0,
            'checkoutHits' => 1,
            'checkoutAttempts' => 2,
            'hitDistribution' => $this->hitDistribution(['S20' => 4, 'D20' => 1, 'T20' => 3]),
            'hitDistributionByOutRule' => $this->hitDistributionByOutRule(doubleout: ['S20' => 4, 'D20' => 1, 'T20' => 3]),
            'mostHitSegment' => ['segment' => '20', 'hits' => 8, 'share' => 88.9],
            'favoriteDoubles' => [['double' => 'D20', 'hits' => 1, 'attempts' => 2, 'hitRate' => 50.0]],
            'highestFinish' => ['score' => 120, 'darts' => 3, 'throws' => ['T20', 'S20', 'D20']],
        ], $this->getProfile($client)['stats']);
    }

    /**
     * The throw endpoint no longer accepts a single of 60, but old games still hold one.
     */
    public function testMissAndStoredSingleAboveTwentyCountInNoFieldButInTheShare(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $game = $this->createGame(GameStatus::Finished, [$player]);
        $this->recordRound($game, 1, [[$player, [60, 0, 20]]]);
        $this->settle($game, new DateTimeImmutable(), [[$player, 1, 0]]);
        $client->loginUser($player);

        $stats = $this->getProfile($client)['stats'];

        self::assertSame($this->hitDistribution(['S20' => 1]), $stats['hitDistribution']);
        self::assertSame(['segment' => '20', 'hits' => 1, 'share' => 33.3], $stats['mostHitSegment']);
    }

    public function testHitDistributionByOutRuleCountsEachGameUnderItsOutRule(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        foreach ([[OutRule::Triple, [20, 20, 5]], [OutRule::Single, [20, 1]]] as [$outRule, $values]) {
            $game = $this->createGame(GameStatus::Finished, [$player]);
            $game->setOutRule($outRule);
            $this->recordRound($game, 1, [[$player, $values]]);
            $this->settle($game, new DateTimeImmutable(), [[$player, 1, 0]]);
        }
        $client->loginUser($player);

        $stats = $this->getProfile($client)['stats'];

        self::assertSame(
            $this->hitDistributionByOutRule(singleout: ['S1' => 1, 'S20' => 1], tripleout: ['S5' => 1, 'S20' => 2]),
            $stats['hitDistributionByOutRule']
        );
        self::assertSame($this->hitDistribution(['S1' => 1, 'S5' => 1, 'S20' => 3]), $stats['hitDistribution']);
    }

    public function testThrowsOutsideFinishedGamesLeaveTheThrowStatisticsUnchanged(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $this->playGame($client, $admin, 160, 'double', $player, $other, [
            [['S20', 'MISS', 'S20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'T20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'D20']],
        ]);
        $client->loginUser($player);
        $before = $this->getProfile($client)['stats'];

        // The request rebooted the kernel, so the users belong to an entity manager that is gone.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(User::class, $player->getId());
        $other = $entityManager->find(User::class, $other->getId());
        self::assertNotNull($player);
        self::assertNotNull($other);
        foreach ([GameStatus::Aborted, GameStatus::Started, GameStatus::Lobby] as $status) {
            $game = $this->createGame($status, [$player, $other]);
            $game->setOutRule(OutRule::Double);
            // recordRound() stores score 0 without a bust, which reads like a checkout.
            $this->recordRound($game, 1, [[$player, [40, 60, 50]]]);
            $this->settle($game, null, [[$player, 1, 0], [$other, 2, 301]]);
        }

        self::assertSame($before, $this->getProfile($client)['stats']);
    }

    /**
     * Single out from 45: 45 (T15), 30 and every dart of round 2 are Checkout attempts, 35 is not.
     */
    public function testSingleOutCheckoutCountsForCheckoutsAndHighestFinishButNotForFavoriteDoubles(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $this->playGame($client, $admin, 45, 'single', $player, $other, [
            [['S10', 'S5', 'S5'], ['S1', 'S1', 'S1']],
            [['MISS', 'S5', 'S20']],
        ]);
        $client->loginUser($player);

        self::assertSame([
            'gamesPlayed' => 1,
            'scoreAverage' => 22.5,
            'wins' => 1,
            'winRate' => 100.0,
            'checkoutRate' => 20.0,
            'checkoutHits' => 1,
            'checkoutAttempts' => 5,
            'hitDistribution' => $this->hitDistribution(['S5' => 3, 'S10' => 1, 'S20' => 1]),
            'hitDistributionByOutRule' => $this->hitDistributionByOutRule(singleout: ['S5' => 3, 'S10' => 1, 'S20' => 1]),
            'mostHitSegment' => ['segment' => '5', 'hits' => 3, 'share' => 50.0],
            'favoriteDoubles' => [],
            'highestFinish' => ['score' => 25, 'darts' => 3, 'throws' => ['MISS', 'S5', 'S20']],
        ], $this->getProfile($client)['stats']);
    }

    public function testBullseyeCheckoutAndTheLosersRecord(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $this->playGame($client, $admin, 125, 'double', $player, $other, [
            [['BULL', 'BULL', 'BULL'], ['S1', 'S1', 'S1']],
            [['BULLSEYE']],
        ]);

        $client->loginUser($player);
        $stats = $this->getProfile($client)['stats'];
        self::assertSame($this->hitDistribution(['BULL' => 3, 'BULLSEYE' => 1]), $stats['hitDistribution']);
        self::assertSame(['segment' => 'BULL', 'hits' => 3, 'share' => 75.0], $stats['mostHitSegment']);
        self::assertSame([['double' => 'BULLSEYE', 'hits' => 1, 'attempts' => 1, 'hitRate' => 100.0]], $stats['favoriteDoubles']);
        self::assertSame(['score' => 50, 'darts' => 1, 'throws' => ['BULLSEYE']], $stats['highestFinish']);

        $client->loginUser($other);
        $stats = $this->getProfile($client)['stats'];
        self::assertSame(
            ['wins' => 0, 'winRate' => 0.0, 'checkoutRate' => null, 'checkoutHits' => 0, 'checkoutAttempts' => 0],
            array_intersect_key($stats, ['wins' => 0, 'winRate' => 0, 'checkoutRate' => 0, 'checkoutHits' => 0, 'checkoutAttempts' => 0])
        );
        self::assertSame(['segment' => '1', 'hits' => 3, 'share' => 100.0], $stats['mostHitSegment']);
        self::assertNull($stats['highestFinish']);
    }

    public function testOnlyFinishedGamesThePlayerTookPartInAppear(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        foreach ([GameStatus::Lobby, GameStatus::Started, GameStatus::Aborted] as $status) {
            $this->createGame($status, [$player, $other]);
        }
        $this->settle($this->createGame(GameStatus::Finished, [$other]), new DateTimeImmutable(), [[$other, 1, 0]]);
        $own = $this->createGame(GameStatus::Finished, [$player, $other]);
        $this->settle($own, new DateTimeImmutable(), [[$player, 1, 0], [$other, 2, 120]]);
        $client->loginUser($player);

        $recentGames = $this->getProfile($client)['recentGames'];

        self::assertSame([$own->getGameId()], array_column($recentGames, 'gameId'));
    }

    /**
     * Per the issue, recentGames lists every finished game with a seat, while stats count only
     * games in which the player threw, as the admin list does. The two can differ.
     */
    public function testFinishedGameWithoutOwnThrowAppearsButIsNotCountedInStats(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $game = $this->createGame(GameStatus::Finished, [$player, $other]);
        $this->recordRound($game, 1, [[$other, [60]]]);
        $this->settle($game, new DateTimeImmutable(), [[$other, 1, 0], [$player, 2, 301]]);
        $client->loginUser($player);

        $profile = $this->getProfile($client);

        self::assertSame(0, $profile['stats']['gamesPlayed']);
        self::assertNull($profile['stats']['scoreAverage']);
        self::assertSame([$game->getGameId()], array_column($profile['recentGames'], 'gameId'));
        self::assertSame(0.0, $profile['recentGames'][0]['roundAverage']);
    }

    public function testReturnsTheTenNewestFinishedGamesNewestFirstByFinishedAtOrDate(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $gameIdsByDay = [];
        foreach (range(1, 11) as $day) {
            $game = $this->createGame(GameStatus::Finished, [$player]);
            $this->settle($game, new DateTimeImmutable(sprintf('2026-10-%02d 12:00:00', $day)), [[$player, 1, 0]]);
            $gameIdsByDay[$day] = $game->getGameId();
        }
        $withoutFinishedAt = $this->createGame(GameStatus::Finished, [$player], new DateTimeImmutable('2026-10-09'));
        $this->settle($withoutFinishedAt, null, [[$player, 1, 0]]);
        $client->loginUser($player);

        $recentGames = $this->getProfile($client)['recentGames'];

        self::assertSame([
            $gameIdsByDay[11],
            $gameIdsByDay[10],
            $gameIdsByDay[9],
            $withoutFinishedAt->getGameId(),
            $gameIdsByDay[8],
            $gameIdsByDay[7],
            $gameIdsByDay[6],
            $gameIdsByDay[5],
            $gameIdsByDay[4],
            $gameIdsByDay[3],
        ], array_column($recentGames, 'gameId'));
        self::assertNull($recentGames[3]['finishedAt']);
    }

    public function testQueryCountDoesNotGrowWithTheNumberOfGames(): void
    {
        self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $this->createPlayedGame($player, $other);
        $queriesForOneGame = $this->countProfileQueries($player);

        foreach (range(2, 10) as $ignored) {
            $this->createPlayedGame($player, $other);
        }
        $queriesForTenGames = $this->countProfileQueries($player);

        self::assertSame($queriesForOneGame, $queriesForTenGames);
    }

    public function testAnonymousGets401(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, self::URI);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAdminGets403(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser('admin', 'ROLE_ADMIN'));

        $client->request(Request::METHOD_GET, self::URI);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * The Public profile carries the same statistics the player sees on their own Profile.
     */
    public function testPlayerReadsAnotherPlayersPublicProfile(): void
    {
        $client = self::createClient();
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $player = $this->createUser('player', 'ROLE_PLAYER')->setDisplayName('Ilias');
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $viewer = $this->createUser('viewer', 'ROLE_PLAYER');
        $this->playGame($client, $admin, 160, 'double', $player, $other, [
            [['S20', 'MISS', 'S20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'T20'], ['S1', 'S1', 'S1']],
            [['T20', 'S20', 'D20']],
        ]);
        $client->loginUser($viewer);

        self::assertSame([
            'playerId' => $player->getId(),
            'displayName' => 'Ilias',
            'stats' => [
                'gamesPlayed' => 1,
                'scoreAverage' => 53.333333333333336,
                'wins' => 1,
                'winRate' => 100.0,
                'checkoutRate' => 50.0,
                'checkoutHits' => 1,
                'checkoutAttempts' => 2,
                'hitDistribution' => $this->hitDistribution(['S20' => 4, 'D20' => 1, 'T20' => 3]),
                'hitDistributionByOutRule' => $this->hitDistributionByOutRule(doubleout: ['S20' => 4, 'D20' => 1, 'T20' => 3]),
                'mostHitSegment' => ['segment' => '20', 'hits' => 8, 'share' => 88.9],
                'favoriteDoubles' => [['double' => 'D20', 'hits' => 1, 'attempts' => 2, 'hitRate' => 50.0]],
                'highestFinish' => ['score' => 120, 'darts' => 3, 'throws' => ['T20', 'S20', 'D20']],
            ],
        ], $this->getPublicProfile($client, $player));
    }

    public function testPlayerReadsTheirOwnPublicProfile(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER')->setDisplayName('Ilias');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($player);

        $profile = $this->getPublicProfile($client, $player);

        self::assertSame([$player->getId(), 'Ilias'], [$profile['playerId'], $profile['displayName']]);
    }

    public function testPublicProfileOfAPlayerWithoutGamesHasEmptyStatsAndTheUsernameAsName(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER')->setDisplayName('');
        $viewer = $this->createUser('viewer', 'ROLE_PLAYER');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($viewer);

        self::assertSame([
            'playerId' => $player->getId(),
            'displayName' => $player->getUsername(),
            'stats' => [
                'gamesPlayed' => 0,
                'scoreAverage' => null,
                'wins' => 0,
                'winRate' => null,
                'checkoutRate' => null,
                'checkoutHits' => 0,
                'checkoutAttempts' => 0,
                'hitDistribution' => $this->hitDistribution(),
                'hitDistributionByOutRule' => $this->hitDistributionByOutRule(),
                'mostHitSegment' => null,
                'favoriteDoubles' => [],
                'highestFinish' => null,
            ],
        ], $this->getPublicProfile($client, $player));
    }

    public function testPublicProfileLeavesOutEmailRecentGamesAndRegistrationDate(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER')->setRegisteredAt(new DateTimeImmutable('2026-03-02 08:15:00'));
        $other = $this->createUser('other', 'ROLE_PLAYER');
        $viewer = $this->createUser('viewer', 'ROLE_PLAYER');
        $this->createPlayedGame($player, $other);
        $client->loginUser($viewer);

        $profile = $this->getPublicProfile($client, $player);

        self::assertSame(1, $profile['stats']['gamesPlayed']);
        foreach (['email', 'recentGames', 'registeredAt'] as $privateField) {
            self::assertArrayNotHasKey($privateField, $profile);
        }
        self::assertStringNotContainsString((string) $player->getEmail(), (string) $client->getResponse()->getContent());
    }

    /**
     * A guest, the admin account and an unknown id answer alike, so the caller cannot tell them apart.
     */
    public function testGuestAdminAccountAndUnknownIdShareOnePublicProfile404(): void
    {
        $client = self::createClient();
        $guest = $this->createUser('guest', 'ROLE_GUEST')->setIsGuest(true);
        $admin = $this->createUser('admin', 'ROLE_ADMIN');
        $viewer = $this->createUser('viewer', 'ROLE_PLAYER');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($viewer);

        $bodies = [];
        foreach ([(int) $guest->getId(), (int) $admin->getId(), 999999999] as $id) {
            $client->request(Request::METHOD_GET, sprintf(self::PUBLIC_URI, $id));
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, (string) $id);
            $bodies[] = $client->getResponse()->getContent();
        }

        self::assertStringContainsString('PLAYER_NOT_FOUND', (string) $bodies[0]);
        self::assertSame([$bodies[0], $bodies[0]], [$bodies[1], $bodies[2]]);
    }

    public function testAnonymousGets401ForAPublicProfile(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');

        $client->request(Request::METHOD_GET, sprintf(self::PUBLIC_URI, $player->getId()));

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAdminGets403ForAPublicProfile(): void
    {
        $client = self::createClient();
        $player = $this->createUser('player', 'ROLE_PLAYER');
        $client->loginUser($this->createUser('admin', 'ROLE_ADMIN'));

        $client->request(Request::METHOD_GET, sprintf(self::PUBLIC_URI, $player->getId()));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringContainsString('ACCESS_DENIED', (string) $client->getResponse()->getContent());
    }

    /**
     * @return array{playerId: int|null, displayName: string|null, stats: array<string, mixed>, ...}
     */
    private function getPublicProfile(KernelBrowser $client, User $player): array
    {
        $client->request(Request::METHOD_GET, sprintf(self::PUBLIC_URI, $player->getId()));
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $client->getResponse()->getContent());

        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['stats'] ?? null);
        /** @var array{playerId: int|null, displayName: string|null, stats: array<string, mixed>, ...} $result */
        $result = $body;

        return $result;
    }

    /**
     * @return array{stats: array<string, mixed>, recentGames: list<array<string, mixed>>, registeredAt: string|null, ...}
     */
    private function getProfile(KernelBrowser $client): array
    {
        $client->request(Request::METHOD_GET, self::URI);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $client->getResponse()->getContent());

        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['stats'] ?? null);
        self::assertIsArray($body['recentGames'] ?? null);
        /** @var array{stats: array<string, mixed>, recentGames: list<array<string, mixed>>, registeredAt: string|null, ...} $result */
        $result = $body;

        return $result;
    }

    /**
     * Requests the Profile on a fresh kernel, so the profiler counts only that request's queries.
     */
    private function countProfileQueries(User $player): int
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->loginUser($player);
        $client->enableProfiler();
        $client->request(Request::METHOD_GET, self::URI);
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        self::assertNotNull($profile);

        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector = $profile->getCollector('db');

        return $dbCollector->getQueryCount();
    }

    private function createPlayedGame(User $player, User $other): void
    {
        // The users may come from a kernel that countProfileQueries() has shut down.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(User::class, $player->getId());
        $other = $entityManager->find(User::class, $other->getId());
        self::assertNotNull($player);
        self::assertNotNull($other);
        $game = $this->createGame(GameStatus::Finished, [$player, $other]);
        $this->recordRound($game, 1, [[$player, [60]], [$other, [20]]]);
        $this->settle($game, new DateTimeImmutable(), [[$player, 1, 0], [$other, 2, 281]]);
    }

    /**
     * Plays a started game through the throw endpoint as the admin, one turn after the other.
     *
     * @param 'single'|'double'|'triple' $outRule
     * @param list<list<list<string>>>   $rounds  per round, the turns of the seated
     *                                            participants in order, each a list of
     *                                            darts such as T20, D16, S5, BULL or MISS
     */
    private function playGame(
        KernelBrowser $client,
        User $admin,
        int $startScore,
        string $outRule,
        User $first,
        User $second,
        array $rounds,
    ): Game {
        $game = $this->createGame(GameStatus::Started, [$first, $second]);
        $game->setStartScore($startScore)
            ->setOutRule(OutRule::from($outRule.'out'))
            ->setRound(1);
        foreach ($game->getGamePlayers() as $seat) {
            $seat->setScore($startScore);
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->loginUser($admin);
        foreach ($rounds as $turns) {
            foreach ($turns as $index => $darts) {
                $participant = 0 === $index ? $first : $second;
                foreach ($darts as $dart) {
                    $client->request(
                        Request::METHOD_POST,
                        sprintf('/api/game/%d/throw/delta', $game->getGameId()),
                        [],
                        [],
                        ['CONTENT_TYPE' => 'application/json'],
                        json_encode(['playerId' => $participant->getId()] + $this->dartPayload($dart), JSON_THROW_ON_ERROR)
                    );
                    self::assertResponseIsSuccessful((string) $client->getResponse()->getContent());
                }
            }
        }

        return $game;
    }

    /**
     * @return array{value: int, isDouble: bool, isTriple: bool}
     */
    private function dartPayload(string $dart): array
    {
        return match (true) {
            'MISS' === $dart => ['value' => 0, 'isDouble' => false, 'isTriple' => false],
            'BULL' === $dart => ['value' => 25, 'isDouble' => false, 'isTriple' => false],
            'BULLSEYE' === $dart => ['value' => 25, 'isDouble' => true, 'isTriple' => false],
            default => [
                'value' => (int) substr($dart, 1),
                'isDouble' => 'D' === $dart[0],
                'isTriple' => 'T' === $dart[0],
            ],
        };
    }

    /**
     * @param array<string, int> $hits per board field; every other field has 0
     *
     * @return list<array{field: string, hits: int}>
     */
    private function hitDistribution(array $hits = []): array
    {
        $fields = [];
        foreach (range(1, 20) as $number) {
            $fields[] = 'S'.$number;
            $fields[] = 'D'.$number;
            $fields[] = 'T'.$number;
        }

        return array_map(
            static fn (string $field): array => ['field' => $field, 'hits' => $hits[$field] ?? 0],
            [...$fields, 'BULL', 'BULLSEYE']
        );
    }

    /**
     * @param array<string, int> $singleout hits per board field in single-out games
     * @param array<string, int> $doubleout hits per board field in double-out games
     * @param array<string, int> $tripleout hits per board field in triple-out games
     *
     * @return array{singleout: list<array{field: string, hits: int}>, doubleout: list<array{field: string, hits: int}>, tripleout: list<array{field: string, hits: int}>}
     */
    private function hitDistributionByOutRule(array $singleout = [], array $doubleout = [], array $tripleout = []): array
    {
        return [
            'singleout' => $this->hitDistribution($singleout),
            'doubleout' => $this->hitDistribution($doubleout),
            'tripleout' => $this->hitDistribution($tripleout),
        ];
    }

    private function createUser(string $label, string $role): User
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = TestUserFactory::create($entityManager, self::USER_PREFIX, $label, [$role]);
        $entityManager->flush();

        return $user;
    }

    /**
     * @param list<User> $participants seated in this order
     */
    private function createGame(GameStatus $status, array $participants, ?DateTimeImmutable $date = null): Game
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $game = new Game()
            ->setDate($date ?? new DateTimeImmutable())
            ->setStartScore(301)
            ->setStatus($status);
        $entityManager->persist($game);

        foreach ($participants as $index => $participant) {
            $seat = new GamePlayers()
                ->setGame($game)
                ->setPlayer($participant)
                ->setPosition($index + 1)
                ->setScore(301)
                ->setIsWinner(false)
                ->setDisplayNameSnapshot((string) $participant->getDisplayName());
            $game->addGamePlayer($seat);
            $entityManager->persist($seat);
        }
        $entityManager->flush();

        return $game;
    }

    /**
     * Marks the game finished with the given results.
     *
     * @param list<array{User, int, int}> $results participant, placement, remaining score
     */
    private function settle(Game $game, ?DateTimeImmutable $finishedAt, array $results): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($results as [$participant, $placement, $score]) {
            foreach ($game->getGamePlayers() as $seat) {
                if ($seat->getPlayer() === $participant) {
                    $seat->setPlacement($placement)->setScore($score)->setIsWinner(1 === $placement);
                }
            }
            if (1 === $placement) {
                $game->setWinner($participant);
            }
        }
        $game->setFinishedAt($finishedAt);
        $entityManager->flush();
    }

    /**
     * @param list<array{User, list<int>}> $throwsByParticipant thrown values per participant
     */
    private function recordRound(Game $game, int $roundNumber, array $throwsByParticipant, bool $finished = true): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = new Round()
            ->setGame($game)
            ->setRoundNumber($roundNumber)
            ->setStartedAt(new DateTimeImmutable('-1 minute'));
        if ($finished) {
            $round->setFinishedAt(new DateTimeImmutable());
        }
        $entityManager->persist($round);

        foreach ($throwsByParticipant as [$participant, $values]) {
            foreach ($values as $index => $value) {
                $entityManager->persist(new RoundThrows()
                    ->setGame($game)
                    ->setRound($round)
                    ->setPlayer($participant)
                    ->setThrowNumber($index + 1)
                    ->setValue($value)
                    ->setIsBust(false)
                    ->setScore(0)
                    ->setTimestamp(new DateTimeImmutable()));
            }
        }
        $entityManager->flush();
    }
}
