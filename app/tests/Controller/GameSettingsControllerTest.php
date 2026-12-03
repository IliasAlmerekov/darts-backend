<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\GameSettingsController;
use App\Dto\GameSettingsRequest;
use App\Dto\GameSettingsResponseDto;
use App\Entity\Game;
use App\Enum\GameStatus;
use App\Exception\Game\GameIdMissingException;
use App\Exception\Game\NoSettingsProvidedException;
use App\Service\Game\GameSettingsServiceInterface;
use App\Service\Security\GameAccessServiceInterface;
use OpenApi\Attributes as OA;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[AllowMockObjectsWithoutExpectations]
final class GameSettingsControllerTest extends TestCase
{
    private GameSettingsController $controller;

    protected function setUp(): void
    {
        $this->controller = new GameSettingsController();
    }

    public function testUpdateSettingsReturnsBadRequestOnError(): void
    {
        $dto = new GameSettingsRequest();
        $game = self::createStub(Game::class);
        $settingsService = $this->createMock(GameSettingsServiceInterface::class);
        $settingsService->method('updateSettings')->willThrowException(new NoSettingsProvidedException());

        $this->expectException(NoSettingsProvidedException::class);
        $this->controller->updateSettings($game, $settingsService, $dto);
    }

    public function testUpdateSettingsReturnsLightweightSettingsPayload(): void
    {
        $dto = new GameSettingsRequest();
        $dto->startScore = 501;
        $dto->doubleOut = true;

        $game = $this->createMock(Game::class);
        $game->expects(self::once())
            ->method('getGameId')
            ->willReturn(55);
        $game->expects(self::once())
            ->method('getStartScore')
            ->willReturn(501);
        $game->expects(self::once())
            ->method('isDoubleOut')
            ->willReturn(true);
        $game->expects(self::once())
            ->method('isTripleOut')
            ->willReturn(false);
        $game->expects(self::once())
            ->method('getStatus')
            ->willReturn(GameStatus::Lobby);

        $settingsService = $this->createMock(GameSettingsServiceInterface::class);
        $settingsService->expects(self::once())
            ->method('updateSettings')
            ->with($game, $dto);

        $response = $this->controller->updateSettings($game, $settingsService, $dto);

        self::assertInstanceOf(GameSettingsResponseDto::class, $response);
        self::assertSame(55, $response->gameId);
        self::assertSame(501, $response->startScore);
        self::assertTrue($response->doubleOut);
        self::assertFalse($response->tripleOut);
        self::assertSame('lobby', $response->status);
    }

    public function testGetSettingsReturnsLightweightSettingsPayload(): void
    {
        $game = $this->createMock(Game::class);
        $game->expects(self::once())
            ->method('getGameId')
            ->willReturn(55);
        $game->expects(self::once())
            ->method('getStartScore')
            ->willReturn(301);
        $game->expects(self::once())
            ->method('isDoubleOut')
            ->willReturn(true);
        $game->expects(self::once())
            ->method('isTripleOut')
            ->willReturn(false);
        $game->expects(self::once())
            ->method('getStatus')
            ->willReturn(GameStatus::Started);

        $gameAccessService = $this->createMock(GameAccessServiceInterface::class);
        $gameAccessService->expects(self::once())
            ->method('assertAdmin');

        $response = $this->controller->getSettings($game, $gameAccessService);

        self::assertInstanceOf(GameSettingsResponseDto::class, $response);
        self::assertSame(55, $response->gameId);
        self::assertSame(301, $response->startScore);
        self::assertTrue($response->doubleOut);
        self::assertFalse($response->tripleOut);
        self::assertSame('started', $response->status);
    }

    public function testCompactSettingsOperationsAreDocumentedAsPreferredFlow(): void
    {
        $updateOperation = new ReflectionMethod(GameSettingsController::class, 'updateSettings')
            ->getAttributes(OA\Patch::class)[0]
            ->newInstance();
        $readOperation = new ReflectionMethod(GameSettingsController::class, 'getSettings')
            ->getAttributes(OA\Get::class)[0]
            ->newInstance();

        self::assertStringContainsString('Bevorzugter Settings-Flow', (string) $updateOperation->description);
        self::assertStringContainsString('GameSettingsResponseDto', (string) $updateOperation->description);
        self::assertStringContainsString('Bevorzugter Read-Flow', (string) $readOperation->description);
        self::assertStringContainsString('vollständigen Spielzustand', (string) $readOperation->description);
    }

    public function testGetSettingsThrowsWhenGameIdIsMissing(): void
    {
        $game = $this->createMock(Game::class);
        $game->expects(self::once())
            ->method('getGameId')
            ->willReturn(null);

        $gameAccessService = $this->createMock(GameAccessServiceInterface::class);
        $gameAccessService->expects(self::once())
            ->method('assertAdmin');

        $this->expectException(GameIdMissingException::class);
        $this->controller->getSettings($game, $gameAccessService);
    }
}
