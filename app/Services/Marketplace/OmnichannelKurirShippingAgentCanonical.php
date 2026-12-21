<?php

namespace App\Services\Marketplace;

/**
 * Canonical Kurir filter labels + legacy alias expansion for SQL filters.
 */
class OmnichannelKurirShippingAgentCanonical
{
    /**
     * Canonical label => known stored / marketplace spellings (include canonical).
     *
     * @var array<string, list<string>>
     */
    private const ALIAS_GROUPS = [
        'JNE Express' => ['JNE Express', 'JNE Expres'],
        'JNE Reguler' => ['JNE Reguler', 'JNE Regular'],
        'J&T Reguler' => ['J&T Reguler', 'JNT Reguler', 'J&T Regular', 'JNT Regular'],
        'J&T Express' => ['J&T Express', 'JNT Express'],
        'J&T Cargo' => ['J&T Cargo', 'JNT Cargo'],
        'J&T Express Hemat' => ['J&T Express Hemat', 'JNT Hemat', 'J&T Hemat'],
        'SiCepat' => ['SiCepat', 'Sicepat'],
        'SiCepat Reg' => ['SiCepat Reg', 'Sicepat Reg', 'SiCepat Reguler', 'Sicepat Reguler'],
        'SiCepat Ekonomis' => ['SiCepat Ekonomis', 'Sicepat Ekonomis'],
        'Anteraja' => ['Anteraja', 'AnterAja'],
        'Anteraja Reguler' => ['Anteraja Reguler', 'AnterAja Reguler'],
        'Anteraja Economy' => ['Anteraja Economy', 'AnterAja Economy'],
        'Anteraja Sameday' => ['Anteraja Sameday', 'AnterAja Sameday'],
        'GoSend Instant' => ['GoSend Instant', 'Gosend Instant', 'Go Send Instant'],
        'GrabExpress Instant' => ['GrabExpress Instant', 'Grab Express Instant'],
        'SPX Instant / Sameday' => ['SPX Instant / Sameday', 'SPX Instant/Sameday', 'SPX Sameday'],
        'Ninja Van' => ['Ninja Van', 'NinjaVan'],
    ];

    public function canonicalLabel(string $label): string
    {
        $label = $this->normalizeWhitespace($label);
        if ($label === '') {
            return '';
        }

        $key = $this->dedupeKey($label);
        $map = $this->aliasKeyToCanonical();

        return $map[$key] ?? $label;
    }

    /**
     * Values for `whereIn('shipping_agent', …)` so legacy spellings still match.
     *
     * @return list<string>
     */
    public function filterMatchValues(string $selected): array
    {
        $selected = $this->normalizeWhitespace($selected);
        if ($selected === '') {
            return [];
        }

        $canonical = $this->canonicalLabel($selected);
        $values = [$selected, $canonical];

        foreach (self::ALIAS_GROUPS as $groupCanonical => $variants) {
            if ($groupCanonical === $canonical) {
                $values = array_merge($values, $variants);
                break;
            }
        }

        return array_values(array_unique(array_filter(array_map(
            fn (string $v) => $this->normalizeWhitespace($v),
            $values,
        ), static fn (string $v) => $v !== '')));
    }

    /**
     * Collapse labels to one canonical per dedupe key (preserves first-seen order).
     *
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

            $canonical = $this->canonicalLabel($label);
            $key = $this->dedupeKey($canonical);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $canonical;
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
     * @return array<string, string> dedupeKey => canonical
     */
    private function aliasKeyToCanonical(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }

        $map = [];
        foreach (self::ALIAS_GROUPS as $canonical => $variants) {
            foreach ($variants as $variant) {
                $map[$this->dedupeKey($variant)] = $canonical;
            }
            $map[$this->dedupeKey($canonical)] = $canonical;
        }

        return $map;
    }

    private function normalizeWhitespace(string $label): string
    {
        return trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    }
}