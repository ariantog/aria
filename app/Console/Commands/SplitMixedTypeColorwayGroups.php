<?php

namespace App\Console\Commands;

use App\Models\ItemGroup;
use App\Services\ItemService;
use App\Services\Items\ItemIdentityBuilder;
use Illuminate\Console\Command;

class SplitMixedTypeColorwayGroups extends Command
{
    protected $signature = 'app:split-mixed-type-colorway-groups
                            {--master= : Only colorway groups whose master matches (substring)}
                            {--dry-run : Report mixed groups and planned moves without writing}';

    protected $description = 'Move SKUs out of colorways that mix multiple manufactured TYPE families (e.g. CPJ + C78 on CI00021)';

    public function handle(ItemIdentityBuilder $identityBuilder, ItemService $itemService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $masterFilter = trim((string) $this->option('master'));

        $query = ItemGroup::query()
            ->whereHas('items', fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('id');

        if ($masterFilter !== '') {
            $query->where('master', 'like', '%'.$masterFilter.'%');
        }

        $mixedGroups = 0;
        $movedItems = 0;

        $query->chunkById(50, function ($groups) use ($dryRun, $identityBuilder, $itemService, &$mixedGroups, &$movedItems) {
            foreach ($groups as $group) {
                $typeCodes = $identityBuilder->manufacturedTypeCodesInGroup($group);

                if (count($typeCodes) <= 1) {
                    continue;
                }

                $mixedGroups++;
                $this->line(sprintf(
                    'mixed group %d master=%s variant=%s types=%s',
                    $group->id,
                    $group->master,
                    $group->variant,
                    implode(',', $typeCodes),
                ));

                $items = $group->items()
                    ->whereNull('deleted_at')
                    ->with(['tags' => fn ($q) => $q->where('type', \App\Models\Tag::TYPE_TYPE), 'group'])
                    ->orderBy('id')
                    ->get();

                foreach ($items as $item) {
                    $beforeGroupId = (int) $item->group_id;

                    if ($dryRun) {
                        $expectedKey = $identityBuilder->itemParentKey($item);
                        $this->line(sprintf('  item %d %s → parent key %s', $item->id, $item->code, $expectedKey));
                        $movedItems++;

                        continue;
                    }

                    $targetGroup = $itemService->relocateItemToCanonicalColorway($item);
                    if ((int) $targetGroup->id !== $beforeGroupId) {
                        $movedItems++;
                        $this->line(sprintf(
                            '  item %d %s: group %d → %d',
                            $item->id,
                            $item->code,
                            $beforeGroupId,
                            $targetGroup->id,
                        ));
                    }
                }
            }
        });

        if ($mixedGroups === 0) {
            $this->info('No colorway groups with multiple TYPE families found.');

            return self::SUCCESS;
        }

        $verb = $dryRun ? 'Would process' : 'Processed';

        $this->info(sprintf(
            '%s %d mixed colorway group(s); %s %d SKU move(s).',
            $verb,
            $mixedGroups,
            $dryRun ? 'would' : 'completed',
            $movedItems,
        ));

        return self::SUCCESS;
    }
}