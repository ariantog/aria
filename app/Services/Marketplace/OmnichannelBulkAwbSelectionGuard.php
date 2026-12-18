<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Collection;

final class OmnichannelBulkAwbSelectionGuard
{
    public const BULK_DENIED_MESSAGE = 'Unduh/minta AWB massal hanya untuk baris berurutan di tabel dengan kurir (shipping agent) yang sama. Pilih satu order, atau baris berurutan dengan kurir yang sama.';

    public static function normalizeShippingAgent(mixed $agent): string
    {
        return mb_strtolower(trim((string) $agent));
    }

    /**
     * @param  list<array{page_index?: int|null, shipping_agent?: string|null, channel?: string, order_ref?: string}>  $selectedRows
     */
    public static function clientSelectionAllowsBulk(array $selectedRows): bool
    {
        if (count($selectedRows) <= 1) {
            return true;
        }

        if (! self::pageIndicesContiguous($selectedRows)) {
            return false;
        }

        return self::agentsUniform(self::agentsFromRowPayloads($selectedRows));
    }

    /**
     * @param  list<array{page_index?: int|string|null, channel?: string, order_ref?: string}>  $rows
     */
    public static function serverBulkSelectionError(array $rows): ?string
    {
        if (count($rows) <= 1) {
            return null;
        }

        $pageIndices = [];
        foreach ($rows as $row) {
            if (! array_key_exists('page_index', $row) || $row['page_index'] === null || $row['page_index'] === '') {
                return self::BULK_DENIED_MESSAGE;
            }
            $pageIndices[] = (int) $row['page_index'];
        }

        sort($pageIndices);
        if (! self::sortedIndicesContiguous($pageIndices)) {
            return self::BULK_DENIED_MESSAGE;
        }

        $agents = self::loadAgentsForRows($rows);
        if ($agents === null) {
            return self::BULK_DENIED_MESSAGE;
        }

        if (! self::agentsUniform($agents)) {
            return self::BULK_DENIED_MESSAGE;
        }

        return null;
    }

    /**
     * @param  list<array{shipping_agent?: string|null}>  $rows
     * @return list<string>
     */
    private static function agentsFromRowPayloads(array $rows): array
    {
        return array_map(
            static fn (array $row) => self::normalizeShippingAgent($row['shipping_agent'] ?? null),
            $rows,
        );
    }

    /**
     * @param  list<string>  $agents
     */
    private static function agentsUniform(array $agents): bool
    {
        if ($agents === []) {
            return true;
        }

        $first = $agents[0];

        foreach ($agents as $agent) {
            if ($agent !== $first) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{page_index?: int|null}>  $selectedRows
     */
    private static function pageIndicesContiguous(array $selectedRows): bool
    {
        $indices = [];
        foreach ($selectedRows as $row) {
            if (! isset($row['page_index']) || $row['page_index'] === null) {
                return false;
            }
            $indices[] = (int) $row['page_index'];
        }

        sort($indices);

        return self::sortedIndicesContiguous($indices);
    }

    /**
     * @param  list<int>  $sortedIndices
     */
    private static function sortedIndicesContiguous(array $sortedIndices): bool
    {
        if ($sortedIndices === []) {
            return true;
        }

        for ($i = 1, $count = count($sortedIndices); $i < $count; $i++) {
            if ($sortedIndices[$i] !== $sortedIndices[$i - 1] + 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{channel?: string, order_ref?: string}>  $rows
     * @return list<string>|null
     */
    private static function loadAgentsForRows(array $rows): ?array
    {
        /** @var Collection<int, object{channel: string, order_ref: string}> $keys */
        $keys = collect($rows)->map(static function (array $row): ?array {
            $channel = strtolower(trim((string) ($row['channel'] ?? '')));
            $orderRef = trim((string) ($row['order_ref'] ?? ''));
            if ($channel === '' || $orderRef === '') {
                return null;
            }

            return ['channel' => $channel, 'order_ref' => $orderRef];
        })->filter();

        if ($keys->count() !== count($rows)) {
            return null;
        }

        $agents = [];
        foreach ($keys as $key) {
            $agent = MarketplaceChannelOrder::query()
                ->where('channel', $key['channel'])
                ->where('order_ref', $key['order_ref'])
                ->value('shipping_agent');

            $agents[] = self::normalizeShippingAgent($agent);
        }

        return $agents;
    }
}