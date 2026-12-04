<?php

declare(strict_types=1);

namespace App\Service\ClientLog;

use App\Dto\ClientLogEntryRequest;
use App\Dto\ClientLogErrorRequest;
use Monolog\Attribute\WithMonologChannel;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Logs frontend entries on the `client` channel, which prod writes to stderr from warning
 * level on, outside the fingers_crossed buffer (#346).
 *
 * The body of a request is at most 16 KB, but a client is not trusted to keep fields short or
 * to redact: each string field is cut at the maximum length its DTO declares, `context` is cut
 * below a fixed depth (the deeper value becomes `[TRUNCATED]`) and after a fixed number of
 * entries per level (a `[TRUNCATED]` key counts the dropped ones), and a context key that
 * names a secret is logged as `[REDACTED]`, the same keys the frontend's clientLogger redacts.
 */
#[WithMonologChannel('client')]
final readonly class ClientLogService implements ClientLogServiceInterface
{
    public const string REDACTED = '[REDACTED]';
    public const string TRUNCATED = '[TRUNCATED]';

    private const string SENSITIVE_KEY_PATTERN = '/'.ClientLogEntryRequest::SENSITIVE_CONTEXT_KEYS.'/i';

    public function __construct(private LoggerInterface $logger)
    {
    }

    #[Override]
    public function record(ClientLogEntryRequest $entry, ?string $clientIp): void
    {
        $level = ClientLogEntryRequest::LEVEL_WARN === $entry->level ? LogLevel::WARNING : LogLevel::ERROR;
        $error = $entry->error;

        $this->logger->log($level, self::truncate($entry->event, ClientLogEntryRequest::EVENT_MAX_LENGTH), [
            'occurredAt' => $entry->occurredAt,
            'path' => $this->truncateOptional($entry->path, ClientLogEntryRequest::PATH_MAX_LENGTH),
            'release' => $this->truncateOptional($entry->release, ClientLogEntryRequest::RELEASE_MAX_LENGTH),
            'error' => $error instanceof ClientLogErrorRequest ? [
                'name' => $this->truncateOptional($error->name, ClientLogErrorRequest::NAME_MAX_LENGTH),
                'message' => $this->truncateOptional($error->message, ClientLogErrorRequest::MESSAGE_MAX_LENGTH),
                'stack' => $this->truncateOptional($error->stack, ClientLogErrorRequest::STACK_MAX_LENGTH),
            ] : null,
            'context' => self::sanitize($entry->context, 1),
            'clientIp' => $clientIp,
        ]);
    }

    private static function sanitize(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return self::truncate($value, ClientLogEntryRequest::CONTEXT_STRING_MAX_LENGTH);
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($depth > ClientLogEntryRequest::CONTEXT_MAX_DEPTH) {
            return self::TRUNCATED;
        }

        $sanitized = [];
        foreach (array_slice($value, 0, ClientLogEntryRequest::CONTEXT_MAX_ITEMS, true) as $key => $nested) {
            $sanitized[$key] = 1 === preg_match(self::SENSITIVE_KEY_PATTERN, (string) $key)
                ? self::REDACTED
                : self::sanitize($nested, $depth + 1);
        }
        $dropped = count($value) - ClientLogEntryRequest::CONTEXT_MAX_ITEMS;
        if ($dropped > 0) {
            $sanitized[self::TRUNCATED] = $dropped;
        }

        return $sanitized;
    }

    private function truncateOptional(?string $value, int $maxLength): ?string
    {
        return null === $value ? null : self::truncate($value, $maxLength);
    }

    private static function truncate(string $value, int $maxLength): string
    {
        return mb_strlen($value) > $maxLength ? mb_substr($value, 0, $maxLength).self::TRUNCATED : $value;
    }
}
