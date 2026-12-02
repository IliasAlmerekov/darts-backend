<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Standard success response with a human-readable message.
 *
 * @serialized
 */
final class SuccessMessageDto
{
    /**
     * @param string $message
     * @param bool   $success
     */
    public function __construct(
        public string $message,
        public bool $success = true,
    ) {
    }
}
