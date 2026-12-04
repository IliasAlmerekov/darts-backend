<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\HealthController;
use App\Controller\InvitationController;
use App\Dto\InvitationResponseDto;
use App\Entity\Game;
use App\Entity\Invitation;
use App\Exception\Game\GameNotFoundException;
use App\Service\Health\DatabaseReadinessProbeInterface;
use App\Service\Invitation\InvitationServiceInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Uid\Uuid;

#[AllowMockObjectsWithoutExpectations]
final class InvitationControllerTest extends TestCase
{
    private InvitationController $controller;
    private ContainerInterface&Stub $container;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->controller = new InvitationController('http://example.test/app', $this->logger);
        $this->container = self::createStub(ContainerInterface::class);
        $this->controller->setContainer($this->container);
    }

    public function testHealthReturnsReadyPayload(): void
    {
        $controller = new HealthController($this->logger, self::createStub(DatabaseReadinessProbeInterface::class));
        $controller->setContainer($this->container);
        $response = $controller->health();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['success' => true, 'status' => 'ok'],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testCreateInvitationReusesExistingInvitation(): void
    {
        $gameId = 42;
        $existingUuid = Uuid::v4()->toRfc4122();

        $game = $this->createMock(Game::class);
        $game->method('getGameId')->willReturn($gameId);

        $existingInvitation = $this->createMock(Invitation::class);
        $existingInvitation->method('getUuid')->willReturn($existingUuid);

        $invitationService = $this->createMock(InvitationServiceInterface::class);
        $invitationService->expects(self::once())
            ->method('getInvitationPayload')
            ->with($game)
            ->willReturn(new InvitationResponseDto($gameId, '/api/invite/join/'.$existingUuid, []));

        $response = $this->controller->createInvitation($game, $invitationService);

        self::assertTrue($response->success);
        self::assertSame($gameId, $response->gameId);
    }

    public function testCreateInvitationCreatesNewInvitationWhenNotExists(): void
    {
        $gameId = 99;

        $game = $this->createMock(Game::class);
        $game->method('getGameId')->willReturn($gameId);

        $createdInvitation = new Invitation();
        $createdInvitation->setGame($game);
        $createdInvitation->setUuid(Uuid::v4());

        $invitationService = $this->createMock(InvitationServiceInterface::class);
        $invitationService->expects(self::once())
            ->method('getInvitationPayload')
            ->with($game)
            ->willReturn(new InvitationResponseDto($gameId, '/api/invite/join/some-uuid', []));

        $response = $this->controller->createInvitation($game, $invitationService);

        self::assertTrue($response->success);
        self::assertSame($gameId, $response->gameId);
    }

    public function testJoinInvitationThrowsWhenGameIdMissing(): void
    {
        $invitation = $this->createMock(Invitation::class);
        $invitation->method('getGameId')->willReturn(null);
        $invitation->method('getUuid')->willReturn('missing-game-id');

        $session = self::createStub(SessionInterface::class);

        $this->logger->expects(self::once())
            ->method('warning')
            ->with('Invite join request is missing a game id.');

        $this->expectException(GameNotFoundException::class);

        $this->controller->joinInvitation($invitation, $session);
    }

    public function testJoinInvitationStoresSessionAndRedirects(): void
    {
        $gameId = 77;
        $uuid = Uuid::v4()->toRfc4122();

        $invitation = $this->createMock(Invitation::class);
        $invitation->method('getGameId')->willReturn($gameId);
        $invitation->method('getUuid')->willReturn($uuid);

        $session = $this->createMock(SessionInterface::class);
        $session->expects(self::once())
            ->method('remove')
            ->with('invitation_uuid');

        $setCalls = [];
        $session->expects(self::exactly(2))
            ->method('set')
            ->willReturnCallback(static function (string $key, mixed $value) use (&$setCalls): void {
                $setCalls[$key] = $value;
            });

        $this->logger->expects(self::exactly(2))
            ->method('info');

        $response = $this->controller->joinInvitation($invitation, $session);

        self::assertSame($gameId, $setCalls['game_id']);
        self::assertSame($uuid, $setCalls['invitation_uuid']);
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('http://example.test/app/', $response->headers->get('Location'));
    }

    public function testJoinLogsDoNotContainInvitationUuid(): void
    {
        $uuid = Uuid::v4()->toRfc4122();
        $invitation = $this->createMock(Invitation::class);
        $invitation->method('getGameId')->willReturn(77);
        $invitation->method('getUuid')->willReturn($uuid);
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $controller = new InvitationController('http://example.test', $logger);
        $controller->setContainer($this->container);
        $controller->joinInvitation($invitation, self::createStub(SessionInterface::class));
        self::assertNotEmpty($handler->getRecords());
        foreach ($handler->getRecords() as $record) {
            self::assertStringNotContainsString($uuid, json_encode([$record->message, $record->context], JSON_THROW_ON_ERROR));
        }
    }
}
