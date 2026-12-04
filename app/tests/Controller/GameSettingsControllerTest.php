<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\GameSettingsController;
use App\Dto\GameSettingsRequest;
use App\Entity\Game;
use App\Enum\GameStatus;
use App\Enum\OutRule;
use App\Exception\Game\GameIdMissingException;
use App\Exception\Game\NoSettingsProvidedException;
use App\Service\Game\GameSettingsServiceInterface;
use App\Service\Security\GameAccessServiceInterface;
use OpenApi\Attributes as OA;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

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
        $dto = new GameSettingsRequest(startScore: 501, doubleOut: true);

        $game = new Game()
            ->setStartScore(501)
            ->setOutRule(OutRule::Double)
            ->setStatus(GameStatus::Lobby);
        new ReflectionProperty(Game::class, 'gameId')->setValue($game, 55);

        $settingsService = $this->createMock(GameSettingsServiceInterface::class);
        $settingsService->expects(self::once())
            ->method('updateSettings')
            ->with($game, $dto);

        $response = $this->controller->updateSettings($game, $settingsService, $dto);

        self::assertSame(55, $response->gameId);
        self::assertSame(501, $response->startScore);
        self::assertTrue($response->doubleOut);
        self::assertFalse($response->tripleOut);
        self::assertSame('lobby', $response->status);
    }

    public function testGetSettingsReturnsLightweightSettingsPayload(): void
    {
        $game = new Game()
            ->setStartScore(301)
            ->setOutRule(OutRule::Double)
            ->setStatus(GameStatus::Started);
        new ReflectionProperty(Game::class, 'gameId')->setValue($game, 55);

        $gameAccessService = $this->createMock(GameAccessServiceInterface::class);
        $gameAccessService->expects(self::once())
            ->method('assertAdmin');

        $response = $this->controller->getSettings($game, $gameAccessService);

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

        self::assertStringContainsString('Bevorzugter Settings-Flow', $updateOperation->description);
        self::assertStringContainsString('GameSettingsResponseDto', $updateOperation->description);
        self::assertStringContainsString('Bevorzugter Read-Flow', $readOperation->description);
        self::assertStringContainsString('vollständigen Spielzustand', $readOperation->description);
    }

    public function testGetSettingsThrowsWhenGameIdIsMissing(): void
    {
        $game = new Game();

        $gameAccessService = $this->createMock(GameAccessServiceInterface::class);
        $gameAccessService->expects(self::once())
            ->method('assertAdmin');

        $this->expectException(GameIdMissingException::class);
        $this->controller->getSettings($game, $gameAccessService);
    }
}
