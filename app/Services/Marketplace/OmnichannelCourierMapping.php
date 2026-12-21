<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\Cache;

/**
 * DB-backed Kurir keys, display labels, and inbound alias resolution.
 *
 * Maintainer CRUD: Omnichannel settings → Kurir mapping. Seed from
 * config/omnichannel_courier_mapping.php on first migration only.
 */
class OmnichannelCourierMapping
{
    private const CACHE_KEY = 'omnichannel.courier_mappings.index.v1';

    private const CACHE_TTL_SECONDS = 300;

    /** @var array<string, array{key: string, label: string, aliases: list<string>, in_filter: bool}>|null */
    private static ?array $entriesByKey = null;

    /** @var array<string, string> lookupKey => canonical slug key */
    private static ?array $lookupKeyToSlug = null;

    /** @var array<string, list<string>> slug key => all match strings for SQL */
    private static ?array $matchValuesByKey = null;

    public function __construct(
        private readonly OmnichannelCourierMappingRepository $repository,
    ) {}

    public function bustCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // migrate/seed may run before the cache table exists (database driver).
        }
        self::$entriesByKey = null;
        self::$lookupKeyToSlug = null;
        self::$matchValuesByKey = null;
    }

    public function filterCatalogLabels(): array
    {
        $out = [];
        foreach ($this->kurirEntries() as $entry) {
            if ($entry['in_filter']) {
                $out[] = $entry['label'];
            }
        }

        return $out;
    }

    public function resolveKey(string $raw): ?string
    {
        $raw = $this->normalizeWhitespace($raw);
        if ($raw === '') {
            return null;
        }

        $lookup = $this->lookupKey($raw);

        return $this->lookupIndexes()['lookupKeyToSlug'][$lookup] ?? null;
    }

    /**
     * Display label for storage, filter UI, and exports.
     */
    public function displayLabel(string $raw): string
    {
        $raw = $this->normalizeWhitespace($raw);
        if ($raw === '') {
            return '';
        }

        $slug = $this->resolveKey($raw);

        return $slug !== null
            ? $this->entryByKey($slug)['label']
            : $raw;
    }

    /** @deprecated Use displayLabel(); kept for call sites from #1577 naming. */
    public function canonicalLabel(string $raw): string
    {
        return $this->displayLabel($raw);
    }

    public function isKnown(string $raw): bool
    {
        return $this->resolveKey($raw) !== null;
    }

    /**
     * @return list<string>
     */
    public function filterMatchValues(string $selected): array
    {
        $selected = $this->normalizeWhitespace($selected);
        if ($selected === '') {
            return [];
        }

        $slug = $this->resolveKey($selected) ?? $this->resolveKey($this->displayLabel($selected));
        if ($slug === null) {
            return [$selected];
        }

        return $this->lookupIndexes()['matchValuesByKey'][$slug] ?? [$selected];
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    public function dedupeLabelsPreservingOrder(array $labels): array
    {
        $out = [];
        $seen = [];

        foreach ($labels as $label) {
            $label = $this->normalizeWhitespace((string) $label);
            if ($label === '') {
                continue;
            }

            $display = $this->displayLabel($label);
            $key = $this->dedupeKey($display);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $display;
        }

        return $out;
    }

    public function dedupeKey(string $label): string
    {
        $label = $this->normalizeWhitespace($label);
        $lower = mb_strtolower($label, 'UTF-8');
        $lower = (string) preg_replace('/\s*\/\s*/u', ' / ', $lower);
        $lower = (string) preg_replace('/\bjnt\b/u', 'j&t', $lower);
        $lower = (string) preg_replace('/\s+/u', ' ', $lower);

        return trim($lower);
    }

    /**
     * @return list<array{key: string, label: string, aliases: list<string>, in_filter: bool}>
     */
    private function kurirEntries(): array
    {
        return Cache::remember(
            self::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->repository->orderedEntries(),
        );
    }

    /**
     * @return array{key: string, label: string, aliases: list<string>, in_filter: bool}
     */
    private function entryByKey(string $slug): array
    {
        $indexes = $this->lookupIndexes();

        return $indexes['entriesByKey'][$slug] ?? [
            'key' => $slug,
            'label' => $slug,
            'aliases' => [],
            'in_filter' => false,
        ];
    }

    /**
     * @return array{
     *   entriesByKey: array<string, array{key: string, label: string, aliases: list<string>, in_filter: bool}>,
     *   lookupKeyToSlug: array<string, string>,
     *   matchValuesByKey: array<string, list<string>>
     * }
     */
    private function lookupIndexes(): array
    {
        if (self::$entriesByKey !== null) {
            return [
                'entriesByKey' => self::$entriesByKey,
                'lookupKeyToSlug' => self::$lookupKeyToSlug ?? [],
                'matchValuesByKey' => self::$matchValuesByKey ?? [],
            ];
        }

        $entriesByKey = [];
        $lookupKeyToSlug = [];
        $matchValuesByKey = [];

        foreach ($this->kurirEntries() as $entry) {
            $slug = $entry['key'];
            $entriesByKey[$slug] = $entry;

            $allStrings = array_merge([$entry['label']], $entry['aliases']);
            $matchSet = [];
            foreach ($allStrings as $s) {
                $s = $this->normalizeWhitespace($s);
                if ($s !== '') {
                    $matchSet[$s] = true;
                }
            }
            $matchValuesByKey[$slug] = array_keys($matchSet);

            foreach (array_keys($matchSet) as $s) {
                $lookupKeyToSlug[$this->lookupKey($s)] = $slug;
            }
            $lookupKeyToSlug[$this->lookupKey($slug)] = $slug;
        }

        self::$entriesByKey = $entriesByKey;
        self::$lookupKeyToSlug = $lookupKeyToSlug;
        self::$matchValuesByKey = $matchValuesByKey;

        return [
            'entriesByKey' => $entriesByKey,
            'lookupKeyToSlug' => $lookupKeyToSlug,
            'matchValuesByKey' => $matchValuesByKey,
        ];
    }

    private function lookupKey(string $label): string
    {
        return $this->dedupeKey($label);
    }

    private function normalizeWhitespace(string $label): string
    {
        return trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    }
}