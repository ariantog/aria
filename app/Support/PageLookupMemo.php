<?php

namespace App\Support;

use Closure;

/**
 * Remembers the answers of small lookups while one read-only page renders.
 *
 * A list page asks the same questions for every row (which prefix has this shop, does this invoice have a
 * sale). Services wrap those lookups in remember(); it only keeps answers inside {@see during()}, which
 * {@see \App\Http\Middleware\MemoizeSchemaLookups} opens around the page. Everywhere else (cron, queue,
 * posting a sale) each call asks the database again, as before.
 */
final class PageLookupMemo
{
    /** @var array<string, mixed>|null null = off */
    private static ?array $answers = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $render
     * @return T
     */
    public static function during(Closure $render): mixed
    {
        $previous = self::$answers;
        self::$answers = [];

        try {
            return $render();
        } finally {
            self::$answers = $previous;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $lookup
     * @return T
     */
    public static function remember(string $key, Closure $lookup): mixed
    {
        if (self::$answers === null) {
            return $lookup();
        }

        if (! array_key_exists($key, self::$answers)) {
            self::$answers[$key] = $lookup();
        }

        return self::$answers[$key];
    }

    /**
     * Puts answers in before they are asked for, when a page fetched them for all its rows in one query.
     * The lookup then reads them with remember($group.':'.$item, ...). Does nothing outside during().
     *
     * @param  array<string, mixed>  $answers  item => answer
     */
    public static function prime(string $group, array $answers): void
    {
        if (self::$answers === null) {
            return;
        }

        foreach ($answers as $item => $answer) {
            self::$answers[$group.':'.$item] = $answer;
        }
    }

    public static function active(): bool
    {
        return self::$answers !== null;
    }

    /**
     * One answer per item: looks up only the items not asked before, in one go.
     *
     * @template T
     *
     * @param  list<string>  $items
     * @param  Closure(list<string>): array<string, T>  $lookupMissing  must answer every item it gets
     * @return array<string, T>
     */
    public static function rememberMany(string $group, array $items, Closure $lookupMissing): array
    {
        if (self::$answers === null) {
            return $lookupMissing($items);
        }

        $missing = array_values(array_filter(
            $items,
            static fn (string $item): bool => ! array_key_exists($group.':'.$item, self::$answers),
        ));
        if ($missing !== []) {
            foreach ($lookupMissing($missing) as $item => $answer) {
                self::$answers[$group.':'.$item] = $answer;
            }
        }

        $answers = [];
        foreach ($items as $item) {
            $answers[$item] = self::$answers[$group.':'.$item];
        }

        return $answers;
    }
}
