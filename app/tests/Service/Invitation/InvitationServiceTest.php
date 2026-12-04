<?php

declare(strict_types=1);

namespace App\Tests\Service\Invitation;

use App\Entity\Game;
use App\Entity\GamePlayers;
use App\Entity\Invitation;
use App\Entity\User;
use App\Enum\GameStatus;
use App\Exception\Game\GameAlreadyStartedException;
use App\Exception\Game\GameJoinNotAllowedException;
use App\Exception\Game\GameNotFoundException;
use App\Exception\Game\SeatsNotEditableException;
use App\Exception\Security\UserNotAuthenticatedException;
use App\Repository\GamePlayersRepositoryInterface;
use App\Repository\InvitationRepositoryInterface;
use App\Service\Invitation\InvitationService;
use App\Service\Player\PlayerManagementServiceInterface;
use App\Service\Security\GameAccessServiceInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Routing\RouterInterface;

#[AllowMockObjectsWithoutExpectations]
final class InvitationServiceTest extends TestCase
{
    private InvitationRepositoryInterface&MockObject $invitationRepository;
    private GamePlayersRepositoryInterface&MockObject $gamePlayersRepository;
    private PlayerManagementServiceInterface&MockObject $playerManagementService;
    private EntityManagerInterface&MockObject $entityManager;
    private RouterInterface&MockObject $router;
    private InvitationService $service;

    protected function setUp(): void
    {
        $this->invitationRepository = $this->createMock(InvitationRepositoryInterface::class);
        $this->gamePlayersRepository = $this->createMock(GamePlayersRepositoryInterface::class);
        $this->playerManagementService = $this->createMock(PlayerManagementServiceInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager
            ->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $func): mixed => $func());
        $this->entityManager->method('contains')->willReturn(false);
        $this->router = $this->createMock(RouterInterface::class);
        $gameAccessService = $this->createMock(GameAccessServiceInterface::class);
        $gameAccessService->method('assertAdmin')->willReturn(new User());

        $this->service = new InvitationService(
            $this->invitationRepository,
            $this->gamePlayersRepository,
            $this->playerManagementService,
            $this->entityManager,
            $this->router,
            $gameAccessService,
        );
    }

    public function testCreateOrGetReturnsExistingInvitation(): void
    {
        $game = new Game()->setGameId(10);
        $existing = new Invitation()->setUuid('uuid')->setGame($game);

        $this->invitationRepository
            ->expects(self::once())
            ->method('findOneByGameIdForShare')
            ->with($game->getGameId())
            ->willReturn($existing);

        $this->entityManager->expects(self::never())->method('persist');
        $this->entityManager->expects(self::never())->method('flush');

        $result = $this->service->createOrGetInvitation($game);

        self::assertSame($existing, $result);
    }

    public function testCreateOrGetCreatesNewInvitationWhenNotFound(): void
    {
        $game = new Game()->setGameId(20);

        $this->invitationRepository
            ->expects(self::once())
            ->method('findOneByGameIdForShare')
            ->with($game->getGameId())
            ->willReturn(null);

        $this->entityManager->expects(self::once())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');

        $result = $this->service->createOrGetInvitation($game);

        self::assertSame(20, $result->getGameId());
        $uuid = $result->getUuid();
        self::assertNotEmpty($uuid);
        self::assertSame(36, strlen($uuid));
    }

    public function testGetInvitationPayloadThrowsGameNotFoundWhenNoGameId(): void
    {
        $this->expectException(GameNotFoundException::class);

        $this->service->getInvitationPayload(new Game()); // gameId null
    }

    public function testGetInvitationPayloadReturnsUsersAndLink(): void
    {
        $game = new Game()->setGameId(30);
        $invitation = new Invitation()->setUuid('abc')->setGame($game);

        $player = new GamePlayers();
        $user = $this->createUserWithId(101, 'u', 'u@test');
        // emulate relation
        $player->setPlayer($user);

        $this->invitationRepository
            ->method('findOneByGameIdForShare')
            ->with($game->getGameId())
            ->willReturn($invitation);

        $this->gamePlayersRepository
            ->expects(self::once())
            ->method('findByGameId')
            ->with(30)
            ->willReturn([$player]);

        $this->router
            ->expects(self::once())
            ->method('generate')
            ->with('join_invitation', ['uuid' => 'abc'])
            ->willReturn('/api/invite/join/abc');

        $payload = $this->service->getInvitationPayload($game);

        self::assertTrue($payload->success);
        self::assertSame(30, $payload->gameId);
        self::assertSame('/api/invite/join/abc', $payload->invitationLink);
        self::assertSame([
            [
                'id' => $user->getId(),
                'username' => $user->getDisplayName(),
            ],
        ], $payload->users);
    }

    public function testGetInvitationPayloadPropagatesParticipantListFailure(): void
    {
        $game = new Game()->setGameId(31);
        $failure = new RuntimeException('participant list failed');

        $this->invitationRepository
            ->method('findOneByGameIdForShare')
            ->willReturn(new Invitation()->setUuid('def')->setGame($game));
        $this->gamePlayersRepository
            ->method('findByGameId')
            ->willThrowException($failure);

        try {
            $this->service->getInvitationPayload($game);
            self::fail('getInvitationPayload() must not swallow the participant list failure.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testJoinInvitedGameRejectsAnUnsavedUser(): void
    {
        $this->playerManagementService->expects(self::never())->method('addPlayer');

        $this->expectException(UserNotAuthenticatedException::class);

        $this->service->joinInvitedGame(50, new User());
    }

    public function testGetUsersForGameReturnsEmptyWhenNoGameId(): void
    {
        $this->gamePlayersRepository->expects(self::never())->method('findByGameId');
        $this->expectException(GameNotFoundException::class);

        $this->service->getInvitationPayload(new Game());
    }

    public function testGetUsersForGameReturnsEmptyWhenNoPlayers(): void
    {
        $game = new Game()->setGameId(55);
        $invitation = new Invitation()->setUuid('uuid-55')->setGame($game);

        $this->invitationRepository->method('findOneByGameIdForShare')->with(55)->willReturn($invitation);
        $this->router->method('generate')->with('join_invitation', ['uuid' => 'uuid-55'])->willReturn('/invite/uuid-55');
        $this->gamePlayersRepository
            ->expects(self::once())
            ->method('findByGameId')
            ->with(55)
            ->willReturn([]);

        $payload = $this->service->getInvitationPayload($game);

        self::assertSame([], $payload->users);
    }

    public function testGetUsersForGameReturnsTheTrimmedSeatName(): void
    {
        $game = new Game()->setGameId(56);
        $invitation = new Invitation()->setUuid('uuid-56')->setGame($game);
        $seat = new GamePlayers()
            ->setPlayer($this->createUserWithId(6, 'mia', 'mia@test'))
            ->setDisplayNameSnapshot(' Mia (joined) ');

        $this->invitationRepository->method('findOneByGameIdForShare')->with(56)->willReturn($invitation);
        $this->router->method('generate')->with('join_invitation', ['uuid' => 'uuid-56'])->willReturn('/invite/uuid-56');
        $this->gamePlayersRepository
            ->expects(self::once())
            ->method('findByGameId')
            ->with(56)
            ->willReturn([$seat]);

        self::assertSame([['id' => 6, 'username' => 'Mia (joined)']], $this->service->getInvitationPayload($game)->users);
    }

    public function testJoinInvitedGameSeatsThePlayer(): void
    {
        $this->playerManagementService
            ->expects(self::once())
            ->method('addPlayer')
            ->with(50, 5);

        self::assertSame(50, $this->service->joinInvitedGame(50, $this->createUserWithId(5, 'player', 'p@test')));
    }

    public function testJoinInvitedGameRejectsWhenGameAlreadyStarted(): void
    {
        $this->playerManagementService->method('addPlayer')->willThrowException(new SeatsNotEditableException(GameStatus::Started));

        $this->expectException(GameAlreadyStartedException::class);

        $this->service->joinInvitedGame(60, $this->createUserWithId(8, 'player2', 'p2@test'));
    }

    #[DataProvider('endedGameStatuses')]
    public function testJoinInvitedGameRejectsEndedGameWithoutClaimingItStarted(GameStatus $status): void
    {
        $this->playerManagementService->method('addPlayer')->willThrowException(new SeatsNotEditableException($status));

        $this->expectException(GameJoinNotAllowedException::class);
        $this->expectExceptionMessage(sprintf('Game cannot be joined while it is %s.', $status->value));

        $this->service->joinInvitedGame(62, $this->createUserWithId(9, 'player3', 'p3@test'));
    }

    /**
     * @return iterable<string, array{GameStatus}>
     */
    public static function endedGameStatuses(): iterable
    {
        yield 'finished' => [GameStatus::Finished];
        yield 'aborted' => [GameStatus::Aborted];
    }

    private function createUserWithId(int $id, string $username, string $email): User
    {
        $user = new User()
            ->setUsername($username)
            ->setEmail($email)
            ->setPassword('secret');

        $ref = new ReflectionProperty(User::class, 'id');
        $ref->setValue($user, $id);

        return $user;
    }
}
