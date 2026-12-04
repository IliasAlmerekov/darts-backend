<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;

/**
 * The error a client log entry reports, as the frontend serializes it. Every field is
 * optional; ClientLogService truncates each one to its limit here before it is logged.
 */
final class ClientLogErrorRequest
{
    public const int NAME_MAX_LENGTH = 200;
    public const int MESSAGE_MAX_LENGTH = 2000;
    public const int STACK_MAX_LENGTH = 8000;

    #[OA\Property(example: 'TypeError')]
    public ?string $name = null;

    #[OA\Property(example: "Cannot read properties of undefined (reading 'id')")]
    public ?string $message = null;

    #[OA\Property(example: "TypeError: Cannot read properties of undefined\n    at GamePage (app.js:1:1)")]
    public ?string $stack = null;
}
