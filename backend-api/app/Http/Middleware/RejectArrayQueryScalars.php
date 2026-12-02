<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2026-12-02 red-team sweep: list endpoints read `search`, `page`, `per_page`, ... with $request->string() /
 * ->integer(), which crash (500 "Array to string conversion") when the query string sends an array
 * (`?search[]=x`). The app never sends these as arrays, so one is refused up front with a 422.
 */
class RejectArrayQueryScalars
{
    private const SCALAR_KEYS = ['search', 'q', 'page', 'per_page', 'kind', 'category', 'sort', 'sort_by', 'sort_dir', 'direction', 'order', 'from', 'to', 'date_from', 'date_to'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::SCALAR_KEYS as $key) {
            if (is_array($request->query($key))) {
                return response()->json([
                    'message' => "The {$key} filter must be plain text.",
                    'errors' => [$key => ["The {$key} filter must be plain text."]],
                ], 422);
            }
        }

        return $next($request);
    }
}
