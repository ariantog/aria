<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Persists Shopee / TikTok AWB PDFs on local disk and tracks paths on channel orders.
 */
class OmnichannelAwbPdfStorage
{
    public const DISK = 'local';

    public const DIRECTORY = 'omnichannel-awb';

    public const DEFAULT_MAX_AGE_DAYS = 7;

    public function relativePath(string $channel, string $orderRef): string
    {
        $safeChannel = preg_replace('/[^a-z0-9_-]+/i', '_', strtolower(trim($channel))) ?: 'unknown';
        $safeRef = preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($orderRef)) ?: 'order';

        return self::DIRECTORY.'/'.$safeChannel.'/'.$safeRef.'.pdf';
    }

    public function readStoredIfPresent(string $channel, string $orderRef, ?int $maxAgeDays = null): ?string
    {
        $maxAgeDays ??= self::DEFAULT_MAX_AGE_DAYS;

        $order = $this->findOrder($channel, $orderRef);
        if ($order === null) {
            return null;
        }

        $path = trim((string) ($order->awb_stored_path ?? ''));
        $storedAt = $order->awb_stored_at;
        if ($path === '' || $storedAt === null) {
            return null;
        }

        if ($storedAt->lt(now()->subDays($maxAgeDays))) {
            return null;
        }

        if (! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        $binary = Storage::disk(self::DISK)->get($path);
        if ($binary === '' || ! str_starts_with($binary, '%PDF')) {
            return null;
        }

        return $binary;
    }

    public function forget(string $channel, string $orderRef): void
    {
        $order = $this->findOrder($channel, $orderRef);
        if ($order !== null) {
            $path = trim((string) ($order->awb_stored_path ?? ''));
            if ($path !== '' && Storage::disk(self::DISK)->exists($path)) {
                Storage::disk(self::DISK)->delete($path);
            }
            if ($this->supportsStoredColumns()) {
                $order->awb_stored_path = null;
                $order->awb_stored_at = null;
                $order->save();
            }

            return;
        }

        $relative = $this->relativePath($channel, $orderRef);
        if (Storage::disk(self::DISK)->exists($relative)) {
            Storage::disk(self::DISK)->delete($relative);
        }
    }

    public function store(string $channel, string $orderRef, string $pdfBinary): void
    {
        if (! str_starts_with($pdfBinary, '%PDF')) {
            throw new \InvalidArgumentException('AWB storage hanya menerima PDF.');
        }

        $relative = $this->relativePath($channel, $orderRef);
        Storage::disk(self::DISK)->put($relative, $pdfBinary);

        $order = $this->findOrder($channel, $orderRef);
        if ($order === null || ! $this->supportsStoredColumns()) {
            return;
        }

        $order->awb_stored_path = mb_substr($relative, 0, 255);
        $order->awb_stored_at = now();
        $order->save();
    }

    /**
     * @return array{files_deleted: int, rows_cleared: int}
     */
    public function purgeOlderThanDays(int $days, bool $dryRun = false): array
    {
        $cutoff = now()->subDays($days);
        $filesDeleted = 0;
        $rowsCleared = 0;

        if (Storage::disk(self::DISK)->exists(self::DIRECTORY)) {
            foreach (Storage::disk(self::DISK)->allFiles(self::DIRECTORY) as $path) {
                $mtime = Storage::disk(self::DISK)->lastModified($path);
                if ($mtime === false || $mtime >= $cutoff->getTimestamp()) {
                    continue;
                }
                if (! $dryRun) {
                    Storage::disk(self::DISK)->delete($path);
                }
                $filesDeleted++;
            }
        }

        if ($this->supportsStoredColumns()) {
            $query = MarketplaceChannelOrder::query()
                ->whereNotNull('awb_stored_at')
                ->where('awb_stored_at', '<', $cutoff);

            $rowsCleared = (clone $query)->count();
            if (! $dryRun && $rowsCleared > 0) {
                $query->update([
                    'awb_stored_path' => null,
                    'awb_stored_at' => null,
                ]);
            }
        }

        return ['files_deleted' => $filesDeleted, 'rows_cleared' => $rowsCleared];
    }

    private function findOrder(string $channel, string $orderRef): ?MarketplaceChannelOrder
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return null;
        }

        return MarketplaceChannelOrder::query()
            ->where('channel', strtolower(trim($channel)))
            ->where('order_ref', $orderRef)
            ->first();
    }

    private function supportsStoredColumns(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_stored_at');
    }
}