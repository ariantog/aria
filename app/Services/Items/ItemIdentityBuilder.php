<?php

namespace App\Services\Items;

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\Tag;
use InvalidArgumentException;

class ItemIdentityBuilder
{
    public const ALL_SIZE_CODE = 'AS';

    /**
     * Production `item_group.name` is varchar(255) (see database/old.sql; widened in 2026_09_03).
     */
    public const GROUP_NAME_MAX_LENGTH = 255;

    /**
     * Manufactured item pcode: [2-3 letters][5 digits]-[2-3 digits] e.g. CX90233-23
     */
    private const ITEM_PCODE_PATTERN = '/^[A-Z]{2,3}[0-9]{5}-[0-9]{2,3}$/i';

    /**
     * Asset lancar pcode: [characters]-[characters] or [characters]-[characters]-[characters]
     * e.g. GLOVE-01, BAG-16-03
     */
    private const ASSET_PCODE_PATTERN = '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+){1,2}$/i';

    /**
     * Leftover manufactured pcodes used a slash (CX00122/03). Canonical form is hyphenated.
     */
    public function normalizeManufacturedPcode(string $pcode): string
    {
        return strtoupper(str_replace('/', '-', trim($pcode)));
    }

    /**
     * Rewrite the first hyphen segment of an asset lancar pcode to the TYPE tag code.
     * gloves-03 + GLOVE → GLOVE-03; BAG-16-03 keeps three segments (legacy color).
     */
    public function applyAssetTypePrefixToPcode(string $pcode, ?Tag $typeTag): string
    {
        $pcode = strtoupper(trim($pcode));
        if ($pcode === '' || $typeTag === null) {
            return $pcode;
        }

        $typeCode = strtoupper(trim((string) $typeTag->code));
        if ($typeCode === '') {
            return $pcode;
        }

        $parts = explode('-', $pcode);
        if (count($parts) < 2) {
            return $typeCode;
        }

        $parts[0] = $typeCode;

        return implode('-', $parts);
    }

    public function validatePcode(ItemType $type, string $pcode): void
    {
        $pcode = $type === ItemType::ITEM
            ? $this->normalizeManufacturedPcode($pcode)
            : strtoupper(trim($pcode));

        if ($pcode === '') {
            throw new InvalidArgumentException('pcode is required');
        }

        $pattern = $type === ItemType::ASSET_LANCAR
          ? self::ASSET_PCODE_PATTERN
          : self::ITEM_PCODE_PATTERN;

        if (! preg_match($pattern, $pcode)) {
            $hint = $type === ItemType::ASSET_LANCAR
              ? 'Expected format like GLOVE-01 or BAG-16-03'
              : 'Expected format like CX90233-23';

            throw new InvalidArgumentException("pcode format invalid. {$hint}");
        }
    }

    /**
     * @return array{master: string, variant: ?string}
     */
    public function parsePcode(ItemType $type, string $pcode): array
    {
        $this->validatePcode($type, $pcode);
        $pcode = $type === ItemType::ITEM
            ? $this->normalizeManufacturedPcode($pcode)
            : strtoupper(trim($pcode));

        if ($type === ItemType::ASSET_LANCAR) {
            return [
                'master' => $pcode,
                'variant' => null,
            ];
        }

        [$master, $variant] = explode('-', $pcode, 2);

        return [
            'master' => $master,
            'variant' => $variant,
        ];
    }

    /**
     * Parent master for a leftover slash pcode, hyphen pcode, or already-canonical master.
     * CX00122/03 and CX00122-03 → CX00122. Bare CX00122 → CX00122.
     */
    public function canonicalManufacturedMaster(string $value): ?string
    {
        $value = strtoupper(trim($value));

        if ($value === '') {
            return null;
        }

        $normalized = $this->normalizeManufacturedPcode($value);

        if (preg_match(self::ITEM_PCODE_PATTERN, $normalized)) {
            return explode('-', $normalized, 2)[0];
        }

        if (preg_match('/^[A-Z]{2,3}[0-9]{5}$/', $normalized)) {
            return $normalized;
        }

        return null;
    }

    /**
     * Stored item_group.master for a colorway group.
     * Manufactured: full colorway pcode (CX00122-03). Asset lancar: TYPE-CODE (GLOVE-07).
     */
    public function groupMaster(ItemType $type, string $pcode): string
    {
        if ($type === ItemType::ITEM) {
            return $this->normalizeManufacturedPcode($pcode);
        }

        return strtoupper(trim($pcode));
    }

    /**
     * Find an existing colorway row by canonical (master, variant), including legacy master shapes.
     *
     * When $manufacturedTypeCode is set (e.g. CPJ vs C78), skips groups whose SKUs belong to
     * another TYPE family or mix multiple TYPE tags on one colorway (legacy CI00021 collisions).
     */
    public function findCanonicalGroup(string $master, string $variant, ?string $manufacturedTypeCode = null): ?ItemGroup
    {
        $master = strtoupper(trim($master));
        $variant = strtoupper(trim($variant));
        $manufacturedTypeCode = $manufacturedTypeCode !== null
            ? strtoupper(trim($manufacturedTypeCode))
            : null;

        $exact = ItemGroup::query()
            ->whereRaw('UPPER(TRIM(master)) = ?', [$master])
            ->whereRaw('UPPER(TRIM(variant)) = ?', [$variant])
            ->orderBy('id')
            ->get();

        foreach ($exact as $candidate) {
            $picked = $this->pickGroupForManufacturedType($candidate, $manufacturedTypeCode);
            if ($picked !== null) {
                return $picked;
            }
        }

        $productionMaster = $this->canonicalManufacturedMaster($master);

        if ($productionMaster === null) {
            return null;
        }

        $legacyMasters = array_values(array_unique(array_filter([
            $productionMaster,
            str_replace('-', '/', $master),
        ])));

        $legacyMatches = ItemGroup::query()
            ->where(function ($query) use ($legacyMasters, $master) {
                foreach ($legacyMasters as $legacyMaster) {
                    $query->orWhereRaw('UPPER(TRIM(master)) = ?', [$legacyMaster]);
                }

                $query->orWhereRaw('UPPER(REPLACE(TRIM(master), "/", "-")) = ?', [$master]);
            })
            ->where(function ($query) use ($variant) {
                $query->whereRaw('UPPER(TRIM(variant)) = ?', [$variant]);

                if ($variant !== '') {
                    $query->orWhereRaw("UPPER(TRIM(variant)) = ''");
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($legacyMatches as $candidate) {
            $picked = $this->pickGroupForManufacturedType($candidate, $manufacturedTypeCode);
            if ($picked !== null) {
                return $picked;
            }
        }

        return null;
    }

    /**
     * Distinct manufactured TYPE tag codes on active SKUs in this colorway (e.g. CPJ, C78).
     *
     * @return list<string>
     */
    public function manufacturedTypeCodesInGroup(ItemGroup $group): array
    {
        return Item::query()
            ->where('group_id', $group->id)
            ->whereNull('deleted_at')
            ->with(['tags' => fn ($q) => $q->where('type', Tag::TYPE_TYPE)])
            ->orderBy('id')
            ->get()
            ->map(fn (Item $item) => $this->manufacturedTypeCode($item))
            ->unique()
            ->values()
            ->all();
    }

    public function groupAcceptsManufacturedType(ItemGroup $group, string $typeCode): bool
    {
        $typeCode = strtoupper(trim($typeCode));
        $codes = $this->manufacturedTypeCodesInGroup($group);

        if ($codes === []) {
            return true;
        }

        if (count($codes) > 1) {
            return false;
        }

        return $codes[0] === $typeCode;
    }

    private function pickGroupForManufacturedType(?ItemGroup $group, ?string $manufacturedTypeCode): ?ItemGroup
    {
        if ($group === null) {
            return null;
        }

        if ($manufacturedTypeCode === null || $manufacturedTypeCode === '') {
            return $group;
        }

        return $this->groupAcceptsManufacturedType($group, $manufacturedTypeCode) ? $group : null;
    }

    /**
     * Parent list key for a stored group master (production master for manufactured items).
     */
    public function canonicalParentMasterFromGroupMaster(string $master): string
    {
        $canonical = $this->canonicalManufacturedMaster($master);

        if ($canonical !== null) {
            return $canonical;
        }

        if (str_contains($master, '/')) {
            return strtoupper(trim(explode('/', $master, 2)[0]));
        }

        return strtoupper(trim($master));
    }

    /**
     * Grouping key variant segment (color number in pcode for items, warna code for assets).
     */
    public function groupVariant(ItemType $type, string $pcode, ?Tag $warnaTag): string
    {
        if ($type === ItemType::ITEM) {
            return $this->parsePcode($type, $pcode)['variant'] ?? '';
        }

        return strtoupper($warnaTag?->code ?? '');
    }

    /**
     * Whether a stored colorway group matches the canonical (master, variant) for pcode + warna.
     * Accepts legacy manufactured master shapes (CX00122, CX00122/03) and empty variant.
     */
    public function groupMatchesExpectedColorway(
        ItemGroup $group,
        ItemType $type,
        string $pcode,
        ?Tag $warnaTag,
    ): bool {
        $pcode = $type === ItemType::ITEM
            ? $this->normalizeManufacturedPcode($pcode)
            : strtoupper(trim($pcode));

        $expectedMaster = strtoupper(trim($this->groupMaster($type, $pcode)));
        $expectedVariant = strtoupper(trim($this->groupVariant($type, $pcode, $warnaTag)));
        $storedMaster = strtoupper(trim((string) ($group->master ?? '')));
        $storedVariant = strtoupper(trim((string) ($group->variant ?? '')));

        if ($storedMaster === '') {
            return false;
        }

        if ($storedMaster === $expectedMaster && $this->variantMatchesExpected($storedVariant, $expectedVariant, $pcode)) {
            return true;
        }

        if ($type !== ItemType::ITEM) {
            return false;
        }

        $normalizedStoredMaster = $this->normalizeManufacturedPcode($storedMaster);
        $productionMaster = $this->canonicalManufacturedMaster($expectedMaster);

        if ($normalizedStoredMaster === $expectedMaster) {
            return $this->variantMatchesExpected($storedVariant, $expectedVariant, $pcode);
        }

        if ($productionMaster !== null && $this->canonicalManufacturedMaster($storedMaster) === $productionMaster) {
            return $this->variantMatchesExpected($storedVariant, $expectedVariant, $pcode);
        }

        return false;
    }

    private function variantMatchesExpected(string $storedVariant, string $expectedVariant, string $pcode): bool
    {
        if ($storedVariant === $expectedVariant) {
            return true;
        }

        if ($storedVariant === '') {
            return true;
        }

        return $this->normalizeManufacturedPcode($storedVariant) === $this->normalizeManufacturedPcode($pcode);
    }

    /**
     * Build the canonical SKU stored in items.code.
     *
     * Item:      {typeTag}-{pcode}-{size?}           e.g. AJD-CX90324-05-S
     * Asset:     {pcode}-{warna}-{size?}              e.g. GLOVE-01-BLACK-S
     * All-size:  omit the trailing -{size} segment
     */
    public function buildCode(
        ItemType $type,
        string $pcode,
        ?Tag $typeTag,
        ?Tag $warnaTag,
        ?Tag $sizeTag,
    ): string {
        $pcode = strtoupper(trim($pcode));
        $segments = [];

        if ($type === ItemType::ITEM) {
            if (! $typeTag) {
                throw new InvalidArgumentException('TYPE tag is required for manufactured items');
            }

            $segments[] = strtoupper($typeTag->code);
            $segments[] = $pcode;
        } else {
            $segments[] = $pcode;

            if (! $warnaTag) {
                throw new InvalidArgumentException('Warna tag is required for asset lancar items');
            }

            $segments[] = strtoupper($warnaTag->code);
        }

        if ($sizeTag && ! $this->isAllSize($sizeTag)) {
            $segments[] = strtoupper($sizeTag->code);
        }

        return implode('-', $segments);
    }

    /**
     * Display name: {product title} - {warna label} - {size?}
     * Manufactured SKUs use the warna tag label (e.g. MINT), not the pcode color number.
     */
    public function buildItemDisplayName(
        ItemType $type,
        string $bareTitle,
        ?Tag $warnaTag,
        ?Tag $sizeTag,
    ): string {
        $bareTitle = $this->bareTitleForDisplayName($bareTitle, $warnaTag);

        if ($type === ItemType::ITEM) {
            return $this->buildManufacturedDisplayName($bareTitle, $sizeTag, $warnaTag);
        }

        return $this->buildName($bareTitle, $warnaTag, $sizeTag);
    }

    /**
     * Prevent duplicate warna segments when legacy group.name already embeds the color label.
     */
    public function bareTitleForDisplayName(string $bareTitle, ?Tag $warnaTag): string
    {
        $bare = strtoupper(trim($bareTitle));

        if ($bare === '' || $warnaTag === null) {
            return $bare;
        }

        $warnaDisplay = strtoupper(trim((string) ($warnaTag->name ?: $warnaTag->code)));

        if ($warnaDisplay === '') {
            return $bare;
        }

        $suffix = ' - '.$warnaDisplay;

        while (str_ends_with($bare, $suffix)) {
            $bare = trim(substr($bare, 0, -strlen($suffix)));
        }

        return $bare;
    }

    /**
     * Manufactured display name: {product title} - {warna?} - {size?}
     * All-size omits size. Warna uses tag name (fallback code), matching item create/edit preview.
     */
    public function buildManufacturedDisplayName(string $bareTitle, ?Tag $sizeTag, ?Tag $warnaTag = null): string
    {
        $parts = [strtoupper(trim($bareTitle))];

        if ($warnaTag) {
            $warnaDisplay = strtoupper(trim((string) ($warnaTag->name ?: $warnaTag->code)));
            if ($warnaDisplay !== '') {
                $parts[] = $warnaDisplay;
            }
        }

        if ($sizeTag && ! $this->isAllSize($sizeTag)) {
            $parts[] = strtoupper($sizeTag->code);
        }

        return implode(' - ', array_filter($parts, fn ($p) => $p !== ''));
    }

    /**
     * Display name: {product title} - {warna} - {size}
     * All-size omits the size segment: {product title} - {warna}
     * e.g. ELBOW STRAP - BLACKWHITE, SLASH RUNNING SHIRT - BLUE - S
     */
    public function buildName(string $groupName, ?Tag $warnaTag, ?Tag $sizeTag): string
    {
        $warnaCode = $warnaTag ? strtoupper(trim((string) $warnaTag->code)) : '';
        $warnaDisplay = $warnaTag
            ? strtoupper(trim((string) ($warnaTag->name ?: $warnaTag->code)))
            : '';
        $product = $this->productDisplayName(
            ItemType::ASSET_LANCAR,
            $groupName,
            $warnaCode,
        );

        $parts = [$product];

        if ($warnaDisplay !== '') {
            $parts[] = $warnaDisplay;
        }

        if ($sizeTag && ! $this->isAllSize($sizeTag)) {
            $parts[] = strtoupper($sizeTag->code);
        }

        return implode(' - ', array_filter($parts, fn ($p) => $p !== ''));
    }

    /**
     * Stored item_group.name: bare product title, or pcode when the title is blank.
     * Color/warna lives on item_group.variant and item display names — not in group.name.
     */
    public function storedGroupName(
        ItemType $type,
        string $productName,
        string $pcode,
        string $groupVariant,
    ): string {
        $productName = strtoupper(trim($productName));
        $pcode = strtoupper(trim($pcode));

        if ($productName === '') {
            return $type === ItemType::ITEM
                ? $this->normalizeManufacturedPcode($pcode)
                : $pcode;
        }

        return $productName;
    }

    /**
     * Trim a stored group name to the production column width.
     */
    public function fitStoredGroupName(string $name): string
    {
        $name = strtoupper(trim($name));

        if ($name === '' || mb_strlen($name) <= self::GROUP_NAME_MAX_LENGTH) {
            return $name;
        }

        return rtrim(mb_substr($name, 0, self::GROUP_NAME_MAX_LENGTH));
    }

    /**
     * Fit the stored group name to the production column width.
     * Multiple colorways may share the same bare title — no uniqueness suffix.
     */
    public function uniqueStoredGroupName(string $storedName, string $master = '', string $variant = ''): string
    {
        return $this->fitStoredGroupName($storedName);
    }

    /**
     * Reverse storedGroupName for item display names (buildName expects the bare product title).
     *
     * Unique item_group.name values may include a color segment and a
     * uniqueness suffix, e.g. "ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)".
     * Those must not leak into the item display name.
     */
    public function productDisplayName(
        ItemType $type,
        string $storedGroupName,
        string $groupVariant,
        string $master = '',
    ): string {
        $name = $this->stripUniquenessSuffix(strtoupper(trim($storedGroupName)), strtoupper(trim($master)));
        $groupVariant = strtoupper(trim($groupVariant));

        if ($groupVariant !== '') {
            $suffix = ' - '.$groupVariant;

            while (str_ends_with($name, $suffix)) {
                $name = strtoupper(trim(substr($name, 0, -strlen($suffix))));
            }
        }

        if ($type === ItemType::ASSET_LANCAR && str_contains($name, ' - ')) {
            return strtoupper(trim(explode(' - ', $name, 2)[0]));
        }

        return $name;
    }

    /**
     * Split a legacy asset lancar SKU into pcode and warna/size remainder.
     *
     * @return array{pcode: string, remainder: string}
     */
    public function splitAssetSku(string $code): array
    {
        $code = strtoupper(trim($code));
        $segments = explode('-', $code);

        if (count($segments) < 3) {
            throw new InvalidArgumentException('Asset code requires at least three hyphen segments.');
        }

        if (count($segments) >= 4 && ctype_digit($segments[2])) {
            $pcode = implode('-', array_slice($segments, 0, 3));

            try {
                $this->validatePcode(ItemType::ASSET_LANCAR, $pcode);
                $remainder = implode('-', array_slice($segments, 3));

                if ($remainder !== '') {
                    return [
                        'pcode' => $pcode,
                        'remainder' => $remainder,
                    ];
                }
            } catch (InvalidArgumentException) {
                // Fall through to two-segment pcode.
            }
        }

        $pcode = $segments[0].'-'.$segments[1];
        $this->validatePcode(ItemType::ASSET_LANCAR, $pcode);
        $remainder = implode('-', array_slice($segments, 2));

        if ($remainder === '') {
            throw new InvalidArgumentException('Missing warna segment after pcode.');
        }

        return [
            'pcode' => $pcode,
            'remainder' => $remainder,
        ];
    }

    public function tagCode(?Tag $tag): string
    {
        return strtoupper($tag?->code ?? '');
    }

    public function isAllSize(?Tag $sizeTag): bool
    {
        return $sizeTag && strtoupper($sizeTag->code) === self::ALL_SIZE_CODE;
    }

    /**
     * Restock parent key (TYPE-VARIANT), e.g. LIFTINGBELT-17 from SKU LIFTINGBELT-17-GREEN-XL.
     * Uses items.pcode when it matches the asset pattern; otherwise derives from items.code.
     */
    public function assetLancarParentPcode(Item $item): string
    {
        $pcode = strtoupper(trim($item->pcode ?? ''));

        if ($pcode !== '' && preg_match(self::ASSET_PCODE_PATTERN, $pcode)) {
            return $pcode;
        }

        $parts = explode('-', strtoupper(trim($item->code ?? '')));

        if (count($parts) >= 4 && ctype_digit($parts[2])) {
            $candidate = implode('-', array_slice($parts, 0, 3));

            if (preg_match(self::ASSET_PCODE_PATTERN, $candidate)) {
                return $candidate;
            }
        }

        if (count($parts) >= 2) {
            return $parts[0].'-'.$parts[1];
        }

        return $pcode !== '' ? $pcode : strtoupper(trim($item->code ?? 'UNKNOWN'));
    }

    /**
     * Resolve the warna tag for identity/buildCode paths.
     * Legacy asset rows may store color on item_group.variant or in items.code without a warna pivot.
     */
    public function warnaTagForItem(Item $item): ?Tag
    {
        $item->loadMissing(['tags', 'group']);

        $warna = $item->tags->firstWhere('type', Tag::TYPE_WARNA);
        if ($warna) {
            return $warna;
        }

        $itemType = $item->type instanceof ItemType ? $item->type : ItemType::coerce($item->type);
        if ($itemType !== ItemType::ASSET_LANCAR) {
            return null;
        }

        $variant = strtoupper(trim((string) ($item->group?->variant ?? '')));
        if ($variant !== '') {
            $fromVariant = Tag::findWarnaTag($variant);
            if ($fromVariant) {
                return $fromVariant;
            }
        }

        $label = $this->assetLancarColorLabel($item);
        if ($label !== '—') {
            return Tag::findWarnaTag($label);
        }

        return null;
    }

    /**
     * Build SKU code when possible; for legacy asset rows without a resolvable warna tag, keep stored code.
     */
    public function buildCodeOrStored(
        ItemType $itemType,
        string $pcode,
        ?Tag $typeTag,
        ?Tag $warnaTag,
        ?Tag $sizeTag,
        ?string $storedCode = null,
    ): string {
        if ($itemType === ItemType::ASSET_LANCAR && ! $warnaTag) {
            $stored = strtoupper(trim((string) $storedCode));
            if ($stored !== '') {
                return $stored;
            }
        }

        return $this->buildCode($itemType, $pcode, $typeTag, $warnaTag, $sizeTag);
    }

    public function assetLancarColorLabel(Item $item): string
    {
        $warna = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_WARNA)
            : null;

        if ($warna) {
            return strtoupper($warna->code);
        }

        $parts = explode('-', strtoupper(trim($item->code ?? '')));
        $pcodeSegmentCount = count(explode('-', $this->assetLancarParentPcode($item)));

        if (count($parts) > $pcodeSegmentCount) {
            return $parts[$pcodeSegmentCount];
        }

        return '—';
    }

    public function assetLancarColorGroupKey(Item $item): string
    {
        $warna = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_WARNA)
            : null;

        if ($warna) {
            return 'tag:'.$warna->id;
        }

        $label = $this->assetLancarColorLabel($item);
        if ($label !== '—') {
            return 'code:'.$label;
        }

        return 'none';
    }

    public function assetLancarSizeCode(Item $item): ?string
    {
        $sizeTag = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_SIZE)
            : null;

        if ($sizeTag) {
            return $this->isAllSize($sizeTag) ? null : strtoupper($sizeTag->code);
        }

        $parts = explode('-', strtoupper(trim($item->code ?? '')));
        $pcodeSegmentCount = count(explode('-', $this->assetLancarParentPcode($item)));
        $sizeIndex = $pcodeSegmentCount + 1;

        if (count($parts) > $sizeIndex) {
            return $parts[$sizeIndex];
        }

        return null;
    }

    /**
     * Parent group key for list/detail hierarchy.
     * Manufactured: 1:{TYPE}:{master pcode}  e.g. 1:AJD:CX93024
     * Asset lancar:  2:{parent pcode}        e.g. 2:GLOVE-01
     */
    public function itemParentKey(Item $item): string
    {
        if ($this->resolveItemType($item) === ItemType::ASSET_LANCAR) {
            return ItemType::ASSET_LANCAR->value.':'.$this->assetLancarParentPcode($item);
        }

        $typeCode = $this->manufacturedTypeCode($item);

        return ItemType::ITEM->value.':'.$typeCode.':'.$this->manufacturedParentMaster($item);
    }

    /**
     * Parent group display label: TYPE + master pcode (manufactured) or parent pcode (asset).
     */
    public function itemParentLabel(Item $item): string
    {
        if ($this->resolveItemType($item) === ItemType::ASSET_LANCAR) {
            return $this->assetLancarParentPcode($item);
        }

        return $this->manufacturedTypeCode($item).' '.$this->manufacturedParentMaster($item);
    }

    public function parentKeyToSlug(string $parentKey): string
    {
        return str_replace(['/', ':'], ['--', '__'], $parentKey);
    }

    public function parentKeyFromSlug(string $slug): string
    {
        return str_replace(['__', '--'], [':', '/'], $slug);
    }

    public function itemColorGroupKey(Item $item): string
    {
        if ($item->type === ItemType::ASSET_LANCAR) {
            return $this->assetLancarColorGroupKey($item);
        }

        $warna = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_WARNA)
            : null;

        if ($warna) {
            return 'tag:'.$warna->id;
        }

        if ($item->group?->variant) {
            return 'variant:'.$item->group->variant;
        }

        return 'none';
    }

    /**
     * @return array{code: string, name: string}
     */
    public function itemColorInfo(Item $item): array
    {
        $itemType = $item->type instanceof ItemType ? $item->type : ItemType::coerce($item->type) ?? ItemType::ITEM;

        if ($itemType === ItemType::ITEM) {
            $variant = strtoupper(trim((string) ($item->group?->variant ?? '')));
            if ($variant !== '') {
                $warna = $item->relationLoaded('tags')
                    ? $item->tags->firstWhere('type', Tag::TYPE_WARNA)
                    : null;

                return [
                    'code' => $variant,
                    'name' => $warna
                        ? strtoupper(trim((string) ($warna->name ?: $warna->code)))
                        : 'Color '.$variant,
                ];
            }
        }

        $warna = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_WARNA)
            : null;

        if ($warna) {
            return [
                'code' => strtoupper($warna->code),
                'name' => $warna->name,
            ];
        }

        $code = $this->assetLancarColorLabel($item);

        return [
            'code' => $code,
            'name' => $code,
        ];
    }

    public function itemSizeCode(Item $item): ?string
    {
        if ($item->type === ItemType::ASSET_LANCAR) {
            return $this->assetLancarSizeCode($item);
        }

        $sizeTag = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_SIZE)
            : null;

        if ($sizeTag) {
            return $this->isAllSize($sizeTag) ? null : strtoupper($sizeTag->code);
        }

        $parts = explode('-', strtoupper(trim($item->code ?? '')));
        if (count($parts) >= 4) {
            return $parts[3];
        }

        return null;
    }

    public function manufacturedTypeCode(Item $item): string
    {
        $typeTag = $item->relationLoaded('tags')
            ? $item->tags->firstWhere('type', Tag::TYPE_TYPE)
            : null;

        if ($typeTag) {
            return strtoupper($typeTag->code);
        }

        $parts = explode('-', strtoupper(trim($item->code ?? '')));

        return $parts[0] ?? 'UNK';
    }

    public function manufacturedParentMaster(Item $item): string
    {
        if ($item->group?->master) {
            return $this->canonicalManufacturedMaster((string) $item->group->master)
                ?? strtoupper(trim((string) $item->group->master));
        }

        $pcode = strtoupper(trim((string) ($item->pcode ?? '')));
        $fromPcode = $this->canonicalManufacturedMaster($pcode);

        if ($fromPcode !== null) {
            return $fromPcode;
        }

        $parts = explode('-', strtoupper(trim((string) ($item->code ?? ''))));
        if (count($parts) >= 2) {
            return $parts[1];
        }

        return $pcode !== '' ? $pcode : 'UNKNOWN';
    }

    /**
     * List/display bare title when no marketing title is stored (manufactured only).
     * Uses TYPE + parent master pcode — color segment omitted (e.g. AJD-CX93023, not CX93023-01).
     */
    public function manufacturedCatalogTitleFallback(Item $item): string
    {
        return $this->manufacturedTypeCode($item).'-'.$this->manufacturedParentMaster($item);
    }

    private function resolveItemType(Item $item): ItemType
    {
        $raw = $item->getAttributes()['type'] ?? null;

        if ($raw instanceof ItemType) {
            return $raw;
        }

        return ItemType::tryFrom((int) $raw) ?? ItemType::ITEM;
    }

    /**
     * Remove legacy uniqueness suffixes: " (MASTER)", " (MASTER/VARIANT)", " (2)".
     */
    public function stripUniquenessSuffix(string $name, string $master = ''): string
    {
        $name = strtoupper(trim($name));
        $master = strtoupper(trim($master));

        return (string) preg_replace_callback(
            '/\s+\(([^)]+)\)/',
            function (array $match) use ($master) {
                $inside = strtoupper(trim($match[1]));

                $looksLikeDisambiguator = ctype_digit($inside)
                    || str_contains($inside, '/')
                    || str_contains($inside, '-')
                    || ($master !== '' && str_starts_with($inside, $master));

                return $looksLikeDisambiguator ? '' : $match[0];
            },
            $name,
        );
    }
}
