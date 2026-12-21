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
        'JNE Expres',
        'JNE YES',
        'JNE Cargo',
        'JNT Reguler',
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
            return array_values(array_filter(array_map(
                static fn ($label) => trim((string) $label),
                $configured,
            ), static fn (string $label) => $label !== ''));
        }

        return self::DEFAULT_LABELS;
    }

    /**
     * @param  list<string>  $distinctFromDatabase
     * @return list<string>
     */
    public function optionsForDropdown(array $distinctFromDatabase): array
    {
        $canonical = $this->canonicalLabels();
        $canonicalLookup = array_fill_keys($canonical, true);

        $extras = [];
        foreach ($distinctFromDatabase as $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            if ($this->shippingAgentResolver->storedLabelLooksIncomplete($label)) {
                continue;
            }
            if (! isset($canonicalLookup[$label])) {
                $extras[] = $label;
            }
        }

        sort($extras, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_merge($canonical, $extras));
    }
}