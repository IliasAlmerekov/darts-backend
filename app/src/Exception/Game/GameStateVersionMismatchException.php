<?php

declare(strict_types=1);

namespace App\Exception\Game;

use App\Exception\ApiHttpException;
use App\Exception\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thrown when a throw or undo names, in If-Match, a state version the game no longer has.
 * The body carries the documented `stateVersion` field: the game's current state version.
 */
final class GameStateVersionMismatchException extends ApiHttpException
{
    /**
     * The 409 description in the OpenAPI document of the throw and undo routes.
     */
    public const string OPENAPI_DESCRIPTION = 'If-Match nennt eine Zustandsversion, die das Spiel nicht mehr hat, z. B. weil derselbe Request wiederholt wurde (`GAME_STATE_VERSION_MISMATCH`). Es wird nichts geändert; `stateVersion` ist die aktuelle Version, der Client lädt das Spiel neu.';

    public function __construct(string $stateVersion)
    {
        parent::__construct(
            ErrorCode::GameStateVersionMismatch,
            Response::HTTP_CONFLICT,
            'The game state changed since the version in If-Match. Reload the game.',
            extraFields: ['stateVersion' => $stateVersion],
        );
    }
}
