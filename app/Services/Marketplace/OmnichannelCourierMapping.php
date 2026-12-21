<?php

namespace App\Services\Marketplace;

/**
 * Config-driven Kurir keys, display labels, and inbound alias resolution.
 *
 * @see config/omnichannel_courier_mapping.php
 */
class OmnichannelCourierMapping
{
    /** @var array<string, array{key: string, label: string, aliases: list<string>, in_filter: bool}>|null */
    private static ?array $entriesByKey = null;

    /** @var array<string, string> lookupKey => canonical slug key */
    private static ?array $lookupKeyToSlug = null;

    /** @var array<string, list<string>> slug key => all match strings for SQL */
    private static ?array $matchValuesByKey = null;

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
        $rows = config('omnichannel_courier_mapping.kurir', []);
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? ''));
            $label = $this->normalizeWhitespace((string) ($row['label'] ?? ''));
            if ($key === '' || $label === '') {
                continue;
            }

            $aliases = [];
            foreach ((array) ($row['aliases'] ?? []) as $alias) {
                $alias = $this->normalizeWhitespace((string) $alias);
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }

            $inFilter = array_key_exists('in_filter', $row)
                ? (bool) $row['in_filter']
                : true;

            $out[] = [
                'key' => $key,
                'label' => $label,
                'aliases' => $aliases,
                'in_filter' => $inFilter,
            ];
        }

        return $out;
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