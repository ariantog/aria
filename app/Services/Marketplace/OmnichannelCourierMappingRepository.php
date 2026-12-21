<?php

namespace App\Services\Marketplace;

use App\Models\OmnichannelCourierMappingEntry;
use Illuminate\Support\Facades\Schema;

class OmnichannelCourierMappingRepository
{
    /**
     * @return list<array{key: string, label: string, aliases: list<string>, in_filter: bool}>
     */
    public function orderedEntries(): array
    {
        if (! Schema::hasTable('omnichannel_courier_mappings')) {
            return $this->fallbackConfigEntries();
        }

        $rows = OmnichannelCourierMappingEntry::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return $this->fallbackConfigEntries();
        }

        $out = [];
        foreach ($rows as $row) {
            $aliases = [];
            foreach ((array) ($row->aliases ?? []) as $alias) {
                $alias = trim((string) $alias);
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }

            $out[] = [
                'key' => (string) $row->slug,
                'label' => trim((string) $row->label),
                'aliases' => $aliases,
                'in_filter' => (bool) $row->in_filter,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{key: string, label: string, aliases: list<string>, in_filter: bool}>
     */
    private function fallbackConfigEntries(): array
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
            $label = trim((string) ($row['label'] ?? ''));
            if ($key === '' || $label === '') {
                continue;
            }

            $aliases = [];
            foreach ((array) ($row['aliases'] ?? []) as $alias) {
                $alias = trim((string) $alias);
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }

            $out[] = [
                'key' => $key,
                'label' => $label,
                'aliases' => $aliases,
                'in_filter' => array_key_exists('in_filter', $row)
                    ? (bool) $row['in_filter']
                    : true,
            ];
        }

        return $out;
    }
}