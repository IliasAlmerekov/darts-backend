<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One warn or error log entry from the frontend (POST /api/client-logs).
 *
 * ClientLogController builds it from the raw body and validates it by hand, because
 * navigator.sendBeacon sends the JSON as text/plain. A missing required field stays
 * uninitialized, which the validator reads as null, so it fails NotBlank. Overlong strings
 * are not rejected: ClientLogService truncates them to the limits declared here, which the
 * OpenAPI descriptions quote.
 */
#[OA\Schema(required: ['level', 'event', 'occurredAt'])]
final class ClientLogEntryRequest
{
    public const string LEVEL_WARN = 'warn';
    public const string LEVEL_ERROR = 'error';

    public const int EVENT_MAX_LENGTH = 200;
    public const int PATH_MAX_LENGTH = 500;
    public const int RELEASE_MAX_LENGTH = 100;
    public const int CONTEXT_STRING_MAX_LENGTH = 1000;
    /** Levels of nesting kept in `context`; a deeper value is replaced. */
    public const int CONTEXT_MAX_DEPTH = 5;
    /** Entries kept per array in `context`. */
    public const int CONTEXT_MAX_ITEMS = 50;
    /** Substrings of a `context` key, in any case, that make the server redact its value. */
    public const string SENSITIVE_CONTEXT_KEYS = 'authorization|cookie|csrf|invitationlink|password|secret|session|token';

    #[OA\Property(enum: [self::LEVEL_WARN, self::LEVEL_ERROR], example: self::LEVEL_ERROR)]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: [self::LEVEL_WARN, self::LEVEL_ERROR])]
    public string $level;

    #[OA\Property(description: 'Name des Ereignisses, wird nach '.self::EVENT_MAX_LENGTH.' Zeichen gekürzt.', example: 'window.error')]
    #[Assert\NotBlank]
    public string $event;

    #[OA\Property(description: 'Zeitpunkt im Browser, ISO 8601 mit Zeitzone, optional mit Sekundenbruchteilen.', format: 'date-time', example: '2026-12-04T10:15:00.000Z')]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D')]
    public string $occurredAt;

    #[OA\Property(description: 'Pfad der Frontend-Seite, wird nach '.self::PATH_MAX_LENGTH.' Zeichen gekürzt.', example: '/game/42')]
    public ?string $path = null;

    #[OA\Property(description: 'Build-Kennung des Frontends, wird nach '.self::RELEASE_MAX_LENGTH.' Zeichen gekürzt.', example: 'a1b2c3d')]
    public ?string $release = null;

    #[OA\Property(
        description: 'Beliebiges JSON, vom Client schon redigiert. Der Server redigiert erneut jeden Schlüssel, der einen dieser Teilstrings enthält, ohne Rücksicht auf Groß- und Kleinschreibung: `'.self::SENSITIVE_CONTEXT_KEYS.'`. Er behält '.self::CONTEXT_MAX_DEPTH.' Ebenen und '.self::CONTEXT_MAX_ITEMS.' Einträge pro Ebene und kürzt Strings nach '.self::CONTEXT_STRING_MAX_LENGTH.' Zeichen.',
        type: 'object',
        nullable: true,
        additionalProperties: true,
    )]
    public mixed $context = null;

    #[OA\Property(description: 'Der gefangene Fehler, ein Objekt. `message` wird nach '.ClientLogErrorRequest::MESSAGE_MAX_LENGTH.' Zeichen gekürzt, `stack` nach '.ClientLogErrorRequest::STACK_MAX_LENGTH.', `name` nach '.ClientLogErrorRequest::NAME_MAX_LENGTH.'.')]
    public ?ClientLogErrorRequest $error = null;
}
