<?php

declare(strict_types=1);

namespace App\Service\Game;

/**
 * The entity tags of an If-Match or If-None-Match header, compared with a game's state version
 * (the `ETag` of GET /api/game/{gameId} without its quotes).
 */
final readonly class StateVersionCondition
{
    /**
     * @param list<string> $tags the comma-separated tags, trimmed, `*` and `W/` kept
     */
    private function __construct(private array $tags)
    {
    }

    /**
     * Null when the header is absent or blank: the request carries no condition.
     */
    public static function fromHeader(?string $header): ?self
    {
        if (null === $header || '' === trim($header)) {
            return null;
        }

        return new self(array_map(trim(...), explode(',', $header)));
    }

    /**
     * Weak comparison, for If-None-Match: `W/"<version>"` matches too.
     */
    public function matchesWeakly(string $stateVersion): bool
    {
        return $this->matches($stateVersion, true);
    }

    /**
     * Strong comparison, for If-Match (RFC 9110): a weak tag never matches.
     */
    public function matchesStrongly(string $stateVersion): bool
    {
        return $this->matches($stateVersion, false);
    }

    private function matches(string $stateVersion, bool $acceptWeak): bool
    {
        foreach ($this->tags as $tag) {
            if ('*' === $tag) {
                return true;
            }

            if (str_starts_with($tag, 'W/')) {
                if (!$acceptWeak) {
                    continue;
                }
                $tag = substr($tag, 2);
            }

            if ($stateVersion === trim($tag, "\"' \t\n\r\0\x0B")) {
                return true;
            }
        }

        return false;
    }
}
