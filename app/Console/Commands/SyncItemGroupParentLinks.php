<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\ItemGroup;
use App\Support\ItemPricing;
use Illuminate\Console\Command;

class SyncItemGroupParentLinks extends Command
{
    protected $signature = 'app:sync-item-group-parent-links
                            {--master= : Only colorway groups whose master matches (substring)}
                            {--dry-run : Report changes without writing}';

    protected $description = 'Relink item_group.parent_id from each colorway sample SKU parent key (fixes mixed TYPE families on one parent page)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $masterFilter = trim((string) $this->option('master'));

        $query = ItemGroup::query()
            ->whereHas('items', fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('id');

        if ($masterFilter !== '') {
            $query->where('master', 'like', '%'.$masterFilter.'%');
        }

        $updated = 0;
        $scanned = 0;

        $query->chunkById(100, function ($groups) use ($dryRun, &$updated, &$scanned) {
            foreach ($groups as $group) {
                $scanned++;

                /** @var Item|null $sample */
                $sample = Item::query()
                    ->where('group_id', $group->id)
                    ->whereNull('deleted_at')
                    ->with(['tags' => fn ($q) => $q->where('type', \App\Models\Tag::TYPE_TYPE), 'group'])
                    ->orderBy('id')
                    ->first();

                if ($sample === null) {
                    continue;
                }

                $before = (int) $group->parent_id;

                if ($dryRun) {
                    $expectedKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($sample);
                    $existing = \App\Models\ItemParent::query()->where('parent_key', $expectedKey)->first();
                    $after = $existing !== null ? (int) $existing->id : -1;

                    if ($before !== $after && $after > 0) {
                        $this->line(sprintf(
                            'group %d: parent_id %d → %d (%s)',
                            $group->id,
                            $before,
                            $after,
                            $expectedKey,
                        ));
                        $updated++;
                    }

                    continue;
                }

                $parent = ItemPricing::ensureParentForItem($sample);
                $after = (int) $parent->id;

                if ($before !== $after) {
                    $updated++;
                    $this->line(sprintf('group %d: parent_id %d → %d', $group->id, $before, $after));
                }
            }
        });

        $verb = $dryRun ? 'Would relink' : 'Relinked';
        $this->info(sprintf('%s %d of %d colorway group(s).', $verb, $updated, $scanned));

        return self::SUCCESS;
    }
}