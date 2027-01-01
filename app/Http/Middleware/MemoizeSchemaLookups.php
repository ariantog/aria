<?php

namespace App\Http\Middleware;

use App\Support\MemoizedSchemaBuilder;
use App\Support\PageLookupMemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers repeated Schema::hasTable()/hasColumn() calls, and the per-row lookups wrapped in
 * {@see PageLookupMemo}, from memory while a read-only page renders.
 * Attach per route only, never to a route that writes; both are off again when the request ends.
 */
class MemoizeSchemaLookups
{
    public function handle(Request $request, Closure $next): Response
    {
        $app = app();
        $app->instance('db.schema', new MemoizedSchemaBuilder($app->make('db.schema')));

        try {
            return PageLookupMemo::during(fn (): Response => $next($request));
        } finally {
            $app->forgetInstance('db.schema');
        }
    }
}
