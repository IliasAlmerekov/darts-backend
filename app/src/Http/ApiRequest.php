<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/** Identifies API requests by path or Accept header. */
final class ApiRequest
{
    public static function matches(Request $request): bool
    {
        return str_starts_with($request->getPathInfo(), '/api/')
            || str_contains($request->headers->get('Accept', ''), 'application/json');
    }
}
