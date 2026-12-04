<?php

declare(strict_types=1);

namespace App\Service\ClientLog;

use App\Dto\ClientLogEntryRequest;

/**
 * Writes frontend log entries to the `client` log channel.
 */
interface ClientLogServiceInterface
{
    /**
     * Logs a validated entry at warning or error level, with long fields truncated, a deep or
     * large context capped, and sensitive context keys redacted.
     */
    public function record(ClientLogEntryRequest $entry, ?string $clientIp): void;
}
