<?php

namespace App\Http\Middleware;

use App\Support\MemoizedSchemaBuilder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers repeated Schema::hasTable()/hasColumn() calls from memory while a read-only page renders.
 * Attach per route only; the plain schema builder is restored when the request ends.
 */
class MemoizeSchemaLookups
{
    public function handle(Request $request, Closure $next): Response
    {
        $app = app();
        $app->instance('db.schema', new MemoizedSchemaBuilder($app->make('db.schema')));

        try {
            return $next($request);
        } finally {
            $app->forgetInstance('db.schema');
        }
    }
}
