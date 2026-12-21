<?php

namespace App\Services\Marketplace;

/**
 * Complete Kurir filter labels for Current orders (ops shipment buckets + DB extras).
 */
class OmnichannelKurirFilterCatalog
{
    /** @var list<string> */
    private const DEFAULT_LABELS = [
        'SPX',
        'SPX Express',
        'SPX Instant / Sameday',
        'J&T Express',
        'J&T Cargo',
        'J&T Express Hemat',
        'JNE Reguler',
        'JNE Express',
        'JNE YES',
        'JNE Cargo',
        'J&T Reguler',
        'JTR',
        'IDX',
        'Paxel',
        'Anteraja',
        'Anteraja Reguler',
        'Anteraja Economy',
        'Anteraja Sameday',
        'SiCepat',
        'SiCepat Reg',
        'SiCepat Ekonomis',
        'GoSend Instant',
        'GrabExpress Instant',
        'Ninja Van',
        'Reguler (Belum Alokasi)',
    ];

    public function __construct(
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private OmnichannelKurirShippingAgentCanonical $kurirCanonical,
    ) {}

    /**
     * Ops-aligned catalog (config override optional).
     *
     * @return list<string>
     */
    public function canonicalLabels(): array
    {
        $configured = config('marketplace.kurir_filter_catalog');
        if (is_array($configured) && $configured !== []) {
            $labels = array_values(array_filter(array_map(
                static fn ($label) => trim((string) $label),
                $configured,
            ), static fn (string $label) => $label !== ''));
        } else {
            $labels = self::DEFAULT_LABELS;
        }

        return $this->kurirCanonical->dedupeLabelsPreservingOrder($labels);
    }

    /**
     * @param  list<string>  $distinctFromDatabase
     * @return list<string>
     */
    public function optionsForDropdown(array $distinctFromDatabase): array
    {
        $canonical = $this->canonicalLabels();
        $canonicalKeys = [];
        foreach ($canonical as $label) {
            $canonicalKeys[$this->kurirCanonical->dedupeKey($label)] = true;
        }

        $extras = [];
        foreach ($distinctFromDatabase as $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            if ($this->shippingAgentResolver->storedLabelLooksIncomplete($label)) {
                continue;
            }

            $normalized = $this->kurirCanonical->canonicalLabel($label);
            $key = $this->kurirCanonical->dedupeKey($normalized);
            if (isset($canonicalKeys[$key])) {
                continue;
            }

            if (! isset($extras[$key])) {
                $extras[$key] = $normalized;
            }
        }

        $extraList = array_values($extras);
        sort($extraList, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_merge($canonical, $extraList));
    }

    /**
     * @return list<string>
     */
    public function sqlMatchValuesForFilter(?string $selected): array
    {
        if ($selected === null || trim($selected) === '') {
            return [];
        }

        return $this->kurirCanonical->filterMatchValues($selected);
    }
}