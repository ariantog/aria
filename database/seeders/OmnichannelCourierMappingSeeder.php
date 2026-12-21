<?php

namespace Database\Seeders;

use App\Models\OmnichannelCourierMappingEntry;
use App\Services\Marketplace\OmnichannelCourierMapping;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class OmnichannelCourierMappingSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('omnichannel_courier_mappings')) {
            return;
        }

        if (OmnichannelCourierMappingEntry::query()->exists()) {
            return;
        }

        $rows = config('omnichannel_courier_mapping.kurir', []);
        if (! is_array($rows) || $rows === []) {
            return;
        }

        $sort = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $slug = trim((string) ($row['key'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            if ($slug === '' || $label === '') {
                continue;
            }

            $aliases = [];
            foreach ((array) ($row['aliases'] ?? []) as $alias) {
                $alias = trim((string) $alias);
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }

            OmnichannelCourierMappingEntry::query()->create([
                'slug' => $slug,
                'label' => $label,
                'aliases' => array_values(array_unique($aliases)),
                'in_filter' => array_key_exists('in_filter', $row)
                    ? (bool) $row['in_filter']
                    : true,
                'sort_order' => $sort,
            ]);
            $sort += 10;
        }

        app(OmnichannelCourierMapping::class)->bustCache();
    }
}