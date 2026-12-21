<?php

namespace App\Services\Marketplace;

/**
 * Kurir filter options for Current orders (config map + unknown DB extras).
 */
class OmnichannelKurirFilterCatalog
{
    public function __construct(
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private OmnichannelCourierMapping $courierMapping,
    ) {}

    /**
     * Ops Kurir entries from config map (`in_filter` order).
     *
     * @return list<string>
     */
    public function canonicalLabels(): array
    {
        return $this->courierMapping->filterCatalogLabels();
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
            $canonicalKeys[$this->courierMapping->dedupeKey($label)] = true;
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

            if ($this->courierMapping->isKnown($label)) {
                continue;
            }

            $normalized = $this->courierMapping->displayLabel($label);
            $key = $this->courierMapping->dedupeKey($normalized);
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

        return $this->courierMapping->filterMatchValues($selected);
    }
}