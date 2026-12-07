<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ThrowAckDto;
use App\Dto\ThrowRequest;
use App\Dto\UndoAckDto;
use App\Entity\Game;
use App\Exception\Game\GameNotFoundException;
use App\Exception\Game\GameStateVersionMismatchException;
use App\Exception\Persistence\ConcurrentChangeException;
use App\Http\Attribute\ApiResponse;
use App\Service\Game\GameStateReaderInterface;
use App\Service\Game\GameThrowServiceInterface;
use App\Service\Game\StateVersionCondition;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity as AttributeMapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoints for recording and undoing throws.
 */
#[OA\Tag(name: 'Game Throws')]
final class GameThrowController extends AbstractController
{
    private const string IF_MATCH_DESCRIPTION = 'Optional: die zuletzt bekannte `stateVersion` als `ETag` von `GET /api/game/{gameId}` (`"<stateVersion>"`), auch als Liste; `*` passt immer, ein schwacher Tag (`W/"..."`) nie. Geprüft wird unter der Sperre des Spiels nach dem Status. Passt keine Version, antwortet die Route mit 409 `GAME_STATE_VERSION_MISMATCH`. Ohne Header wird nicht geprüft.';

    /**
     * Records a throw and returns compact delta payload.
     */
    #[OA\Parameter(name: 'gameId', in: 'path', required: true, schema: new OA\Schema(type: 'integer', example: 123))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ThrowRequest::class)))]
    #[OA\Response(
        response: Response::HTTP_OK,
        description: 'Kompakter Delta-Ack nach einem Wurf.',
        content: new OA\JsonContent(ref: new Model(type: ThrowAckDto::class))
    )]
    #[OA\Parameter(name: 'If-Match', description: self::IF_MATCH_DESCRIPTION, in: 'header', required: false, schema: new OA\Schema(type: 'string', example: '"c9a4f0d9..."'))]
    #[OA\Response(
        response: Response::HTTP_CONFLICT,
        description: 'Wurf ist im aktuellen Zustand nicht erlaubt. '.GameStateVersionMismatchException::OPENAPI_DESCRIPTION.' '.ConcurrentChangeException::OPENAPI_DESCRIPTION,
        content: new OA\JsonContent(ref: '#/components/schemas/ThrowConflict')
    )]
    #[ApiResponse]
    #[OA\Response(response: Response::HTTP_BAD_REQUEST, description: 'Der Request-Body ist kein gültiges JSON (`REQUEST_INVALID_JSON_BODY`).', content: new OA\JsonContent(ref: '#/components/schemas/ApiError'))]
    #[OA\Response(response: Response::HTTP_UNPROCESSABLE_ENTITY, description: 'Der Request-Body ist ungültig und besteht die Validierung nicht.', content: new OA\JsonContent(ref: '#/components/schemas/RequestValidationFailed'))]
    #[OA\Response(response: Response::HTTP_FORBIDDEN, description: 'Zugriff verweigert: Nur ROLE_ADMIN (das Tablet) darf diese Route nutzen (`ACCESS_DENIED`).', content: new OA\JsonContent(ref: '#/components/schemas/ApiError'))]
    #[OA\Response(response: Response::HTTP_NOT_FOUND, description: GameNotFoundException::OPENAPI_DESCRIPTION, content: new OA\JsonContent(ref: '#/components/schemas/ApiError'))]
    #[Route('/api/game/{gameId}/throw/delta', name: 'app_game_throw_delta', methods: ['POST'], format: 'json')]
    public function throwDelta(int $gameId, GameThrowServiceInterface $gameThrowService, GameStateReaderInterface $gameStateReader, #[MapRequestPayload] ThrowRequest $dto, Request $request): ThrowAckDto
    {
        return $gameThrowService->recordThrowAck($gameId, $dto, $gameStateReader, $this->ifMatch($request));
    }

    /**
     * Undoes the last recorded throw and returns compact delta payload.
     */
    #[OA\Parameter(name: 'gameId', in: 'path', required: true, schema: new OA\Schema(type: 'integer', example: 123))]
    #[OA\Response(
        response: Response::HTTP_OK,
        description: 'Kompakter Delta-Ack nach dem Rückgängigmachen des letzten Wurfs.',
        content: new OA\JsonContent(ref: new Model(type: UndoAckDto::class))
    )]
    #[ApiResponse]
    #[OA\Response(response: Response::HTTP_FORBIDDEN, description: 'Zugriff verweigert: Nur ROLE_ADMIN (das Tablet) darf diese Route nutzen (`ACCESS_DENIED`).', content: new OA\JsonContent(ref: '#/components/schemas/ApiError'))]
    #[OA\Parameter(name: 'If-Match', description: self::IF_MATCH_DESCRIPTION, in: 'header', required: false, schema: new OA\Schema(type: 'string', example: '"c9a4f0d9..."'))]
    #[OA\Response(response: Response::HTTP_CONFLICT, description: 'Das Spiel ist in der Lobby oder abgebrochen (`GAME_THROW_NOT_ALLOWED`); es wird nichts gelöscht. Oder der letzte Wurf hat das Spiel beendet, und das Spiel ist nicht das neueste Spiel (`GAME_NOT_NEWEST`). Das Rückgängigmachen würde das laufende Spiel abbrechen. '.GameStateVersionMismatchException::OPENAPI_DESCRIPTION.' '.ConcurrentChangeException::OPENAPI_DESCRIPTION, content: new OA\JsonContent(ref: '#/components/schemas/ThrowConflict'))]
    #[OA\Response(response: Response::HTTP_NOT_FOUND, description: GameNotFoundException::OPENAPI_DESCRIPTION, content: new OA\JsonContent(ref: '#/components/schemas/ApiError'))]
    #[Route('/api/game/{gameId}/throw/delta', name: 'app_game_throw_undo_delta', methods: ['DELETE'], format: 'json')]
    public function undoThrowDelta(#[AttributeMapEntity(id: 'gameId')] Game $game, GameThrowServiceInterface $gameThrowService, GameStateReaderInterface $gameStateReader, Request $request): UndoAckDto
    {
        return $gameThrowService->undoThrowAck($game, $gameStateReader, $this->ifMatch($request));
    }

    private function ifMatch(Request $request): ?StateVersionCondition
    {
        return StateVersionCondition::fromHeader($request->headers->get('If-Match'));
    }
}
