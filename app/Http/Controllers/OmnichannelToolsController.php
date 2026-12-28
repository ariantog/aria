<?php

namespace App\Http\Controllers;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Omnichannel;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use App\Services\Marketplace\OmnichannelOnOrderReconcileDiagnostics;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use App\Services\Marketplace\MarketplaceOnOrderActiveReservationSum;
use App\Services\Marketplace\OmnichannelOnOrderReservationBackfillService;
use App\Services\Omnichannel\OmnichannelToolsPanduanPdfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class OmnichannelToolsController extends Controller
{
    private const PREVIEW_DRIFT_DEFAULT_LIMIT = 100;

    public function panduanPdf(Request $request, OmnichannelToolsPanduanPdfService $pdf): Response
    {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        return $pdf->download();
    }

    public function index(
        Request $request,
        OmnichannelOnOrderReconcileService $reconcile,
        OmnichannelOnOrderReconcileDiagnostics $diagnostics,
        MarketplaceOnOrderActiveReservationSum $activeReservationSum,
    ): View|RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        if (! $reconcile->ready()) {
            return view('omnichannel.tools', [
                'ready' => false,
                'filters' => $this->filtersFromRequest($request),
                'warehouseOptions' => [],
                'diagnostics' => [],
                'driftRows' => [],
                'driftMeta' => [],
                'actionResult' => session('omnichannel_tools_action_result'),
                'flash' => $this->flashFromSession(),
            ]);
        }

        $filters = $this->filtersFromRequest($request);
        $wantsDriftPreview = $this->wantsDriftPreview($filters);
        $warehouseOptions = $this->warehouseOptions($activeReservationSum);

        if ($wantsDriftPreview) {
            $driftLimit = $filters['limit'] ?? self::PREVIEW_DRIFT_DEFAULT_LIMIT;
            $includeOpenOrderCounts = $filters['warehouse_id'] !== null;
            $summary = $diagnostics->summarize($filters['warehouse_id'], $includeOpenOrderCounts);
            $rows = $this->buildDriftRowsForFilters($reconcile, $filters, $driftLimit);
            $filters['limit'] = $driftLimit;
        } else {
            $summary = $diagnostics->summarize($filters['warehouse_id'], includeOpenOrderCounts: false);
            $rows = collect();
        }

        return view('omnichannel.tools', [
            'ready' => true,
            'filters' => $filters,
            'warehouseOptions' => $warehouseOptions,
            'diagnostics' => $summary,
            'driftRows' => $this->presentDriftRows($rows),
            'driftMeta' => [
                'count' => $rows->count(),
                'requires_force_count' => $rows->filter(fn ($row) => $row->requires_force)->count(),
                'empty_ledger_hint' => $wantsDriftPreview ? $this->emptyLedgerHint($summary) : null,
                'drift_preview_deferred' => ! $wantsDriftPreview,
                'sku_no_match' => $wantsDriftPreview && filled($filters['sku'] ?? null) && $rows->isEmpty()
                    && $this->resolveItemIdsFromSku($filters['sku']) === [],
            ],
            'actionResult' => session('omnichannel_tools_action_result'),
            'flash' => $this->flashFromSession(),
        ]);
    }

    public function previewDrift(Request $request): RedirectResponse
    {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'integer', 'min:1'],
            'sku' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $sku = isset($validated['sku']) ? trim((string) $validated['sku']) : '';
        $limit = $validated['limit'] ?? self::PREVIEW_DRIFT_DEFAULT_LIMIT;

        return redirect()->route('omnichannel.tools.index', array_filter([
            'drift' => '1',
            'warehouse_id' => $validated['warehouse_id'] ?? null,
            'item_id' => $validated['item_id'] ?? null,
            'sku' => $sku !== '' ? $sku : null,
            'limit' => $limit,
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    public function fixOnOrderDrift(
        Request $request,
        OmnichannelOnOrderReconcileService $reconcile,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        if (! $reconcile->ready()) {
            return redirect()
                ->route('omnichannel.tools.index')
                ->with('error', 'Tabel warehouse_item.on_order atau marketplace_on_order_reservations belum tersedia.');
        }

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'sku' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'pairs' => ['required', 'array', 'min:1'],
            'pairs.*.pick' => ['sometimes'],
            'pairs.*.warehouse_id' => ['required', 'integer', 'min:1'],
            'pairs.*.item_id' => ['required', 'integer', 'min:1'],
        ]);

        $selectedPairs = collect($validated['pairs'])
            ->filter(static fn (array $pair) => ! empty($pair['pick']))
            ->values();

        if ($selectedPairs->isEmpty()) {
            return $this->redirectWithDriftFilters($validated)
                ->with('error', 'Pilih minimal satu baris selisih untuk diperbaiki.');
        }

        $driftRows = collect();
        foreach ($selectedPairs as $pair) {
            $whId = (int) $pair['warehouse_id'];
            $itemId = (int) $pair['item_id'];
            $match = $reconcile->buildDriftRows($whId, $itemId, 1)->first();
            if ($match !== null) {
                $driftRows->push($match);
            }
        }

        if ($driftRows->isEmpty()) {
            return $this->redirectWithDriftFilters($validated)
                ->with('error', 'Tidak ada selisih aktif pada baris terpilih (mungkin sudah diperbaiki).');
        }

        $stats = $reconcile->applyRows($driftRows, allowDecrease: true);
        $fixed = $stats['updated'] + $stats['created'];

        $message = sprintf(
            'On order diperbaiki untuk %d baris (%d gudang×SKU). Melewati non-fisik: %d.',
            $fixed,
            $driftRows->count(),
            $stats['skipped_non_physical'],
        );

        return $this->redirectWithDriftFilters($validated)->with([
            'success' => $message,
            'omnichannel_tools_action_result' => [
                'action' => 'fix_drift',
                'execute' => true,
                'applied' => $stats,
                'drift_count' => 0,
                'message' => $message,
            ],
        ]);
    }

    public function backfillReservations(
        Request $request,
        OmnichannelOnOrderReservationBackfillService $backfill,
        OmnichannelOnOrderReconcileDiagnostics $diagnostics,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'execute' => ['sometimes', 'boolean'],
            'fetch_order_lines' => ['sometimes', 'boolean'],
            'execute_confirm' => ['nullable', 'string', 'max:32'],
        ]);

        $execute = (bool) ($validated['execute'] ?? false);
        $fetchLines = (bool) ($validated['fetch_order_lines'] ?? false);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;

        if ($execute && ($validated['execute_confirm'] ?? '') !== 'BACKFILL') {
            return $this->redirectWithFilters($validated)
                ->with('error', 'Konfirmasi eksekusi backfill: ketik BACKFILL pada field konfirmasi.');
        }

        if (! $backfill->enabled()) {
            return $this->redirectWithFilters($validated)
                ->with('error', 'Backfill membutuhkan MARKETPLACE_ON_ORDER_ENABLED dan tabel marketplace.');
        }

        if ($fetchLines && ! $execute) {
            return $this->redirectWithFilters($validated)
                ->with('error', 'Fetch order lines dari API hanya didukung saat eksekusi backfill (bukan dry-run).');
        }

        $limit = isset($validated['limit']) ? (int) $validated['limit'] : null;
        $stats = $backfill->backfill($warehouseId, $limit, $execute, $fetchLines);
        $summary = $diagnostics->summarize($warehouseId, $warehouseId !== null);

        $message = sprintf(
            'Backfill: scanned %d, eligible %d, with lines %d (%d lines), skipped existing res. %d, no lines %d%s.',
            $stats['orders_scanned'],
            $stats['orders_eligible'],
            $stats['orders_with_lines'],
            $stats['reservation_lines'],
            $stats['skipped_has_reservations'],
            $stats['skipped_no_lines'],
            $execute ? ' — DITERAPKAN' : ' — dry-run',
        );

        return $this->redirectWithFilters($validated)->with([
            'success' => $message,
            'omnichannel_tools_action_result' => [
                'action' => 'backfill',
                'execute' => $execute,
                'stats' => $stats,
                'diagnostics' => $summary,
                'message' => $message,
            ],
        ]);
    }

    public function applyReconcile(
        Request $request,
        OmnichannelOnOrderReconcileService $reconcile,
        OmnichannelOnOrderReconcileDiagnostics $diagnostics,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        if (! $reconcile->ready()) {
            return redirect()
                ->route('omnichannel.tools.index')
                ->with('error', 'Tabel warehouse_item.on_order atau marketplace_on_order_reservations belum tersedia.');
        }

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'integer', 'min:1'],
            'sku' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'execute' => ['sometimes', 'boolean'],
            'force' => ['sometimes', 'boolean'],
            'execute_confirm' => ['nullable', 'string', 'max:32'],
            'force_confirm' => ['nullable', 'string', 'max:32'],
        ]);

        $execute = (bool) ($validated['execute'] ?? false);
        $force = (bool) ($validated['force'] ?? false);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : null;
        $filterBag = [
            'warehouse_id' => $warehouseId,
            'item_id' => isset($validated['item_id']) ? (int) $validated['item_id'] : null,
            'sku' => filled($validated['sku'] ?? null) ? trim((string) $validated['sku']) : null,
        ];

        $rows = $this->buildDriftRowsForFilters($reconcile, $filterBag, $limit);
        $summary = $diagnostics->summarize($warehouseId, $warehouseId !== null);

        if ($execute) {
            if (($validated['execute_confirm'] ?? '') !== 'APPLY') {
                return $this->redirectWithFilters($validated)
                    ->with('error', 'Konfirmasi apply reconcile: ketik APPLY pada field konfirmasi.');
            }
            if ($force && ($validated['force_confirm'] ?? '') !== 'FORCE') {
                return $this->redirectWithFilters($validated)
                    ->with('error', 'Opsi force aktif: ketik FORCE pada field konfirmasi force.');
            }
        }

        if ($rows->isEmpty()) {
            $message = 'Tidak ada drift — warehouse_item.on_order sudah selaras dengan Σ reservasi aktif.';

            return $this->redirectWithFilters($validated)->with([
                'success' => $message,
                'omnichannel_tools_action_result' => [
                    'action' => 'apply',
                    'execute' => false,
                    'drift_count' => 0,
                    'diagnostics' => $summary,
                    'message' => $message,
                ],
            ]);
        }

        if (! $execute) {
            $message = sprintf('%d baris drift (preview dry-run — tidak ada tulis DB).', $rows->count());

            return $this->redirectWithFilters($validated)->with([
                'success' => $message,
                'omnichannel_tools_action_result' => [
                    'action' => 'apply',
                    'execute' => false,
                    'drift_count' => $rows->count(),
                    'requires_force_count' => $rows->filter(fn ($row) => $row->requires_force)->count(),
                    'diagnostics' => $summary,
                    'message' => $message,
                ],
            ]);
        }

        $stats = $reconcile->applyRows($rows, $force);
        $message = sprintf(
            'Apply reconcile: %d updated, %d created. Skipped (needs force): %d. Skipped (non-physical gudang): %d.',
            $stats['updated'],
            $stats['created'],
            $stats['skipped_requires_force'],
            $stats['skipped_non_physical'],
        );

        return $this->redirectWithFilters($validated)->with([
            'success' => $message,
            'omnichannel_tools_action_result' => [
                'action' => 'apply',
                'execute' => true,
                'force' => $force,
                'applied' => $stats,
                'drift_count' => $rows->count(),
                'diagnostics' => $summary,
                'message' => $message,
            ],
        ]);
    }

    public function syncFromLedger(
        Request $request,
        MarketplaceOnOrderLedgerSync $ledgerSync,
        OmnichannelOnOrderReconcileService $reconcile,
        OmnichannelOnOrderReconcileDiagnostics $diagnostics,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        if (! $ledgerSync->ready()) {
            return redirect()
                ->route('omnichannel.tools.index')
                ->with('error', 'Tabel warehouse_item.on_order atau marketplace_on_order_reservations belum tersedia.');
        }

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'integer', 'min:1'],
            'sku' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'execute' => ['sometimes', 'boolean'],
            'execute_confirm' => ['nullable', 'string', 'max:32'],
        ]);

        $execute = (bool) ($validated['execute'] ?? false);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $itemId = isset($validated['item_id']) ? (int) $validated['item_id'] : null;
        $sku = filled($validated['sku'] ?? null) ? trim((string) $validated['sku']) : null;
        if ($sku !== null) {
            $ids = $this->resolveItemIdsFromSku($sku);
            if (count($ids) === 1) {
                $itemId = $ids[0];
            }
        }

        $driftRows = $sku !== null && count($this->resolveItemIdsFromSku($sku)) > 1
            ? $this->buildDriftRowsForFilters($reconcile, [
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'sku' => $sku,
            ], null)
            : $reconcile->buildDriftRows($warehouseId, $itemId, null);
        $summary = $diagnostics->summarize($warehouseId, $warehouseId !== null);

        if ($execute && ($validated['execute_confirm'] ?? '') !== 'SYNC') {
            return $this->redirectWithFiltersForLedgerSync($validated)
                ->with('error', 'Konfirmasi ledger sync: ketik SYNC pada field konfirmasi.');
        }

        if ($driftRows->isEmpty()) {
            $message = 'Tidak ada drift — on_order sudah sama dengan Σ reservasi aktif.';

            return $this->redirectWithFiltersForLedgerSync($validated)->with([
                'success' => $message,
                'omnichannel_tools_action_result' => [
                    'action' => 'ledger_sync',
                    'execute' => false,
                    'drift_count' => 0,
                    'diagnostics' => $summary,
                    'message' => $message,
                ],
            ]);
        }

        if (! $execute) {
            $message = sprintf(
                '%d pasangan drift (preview dry-run — tidak ada tulis DB). Gunakan eksekusi + SYNC untuk menyamakan kolom dari ledger.',
                $driftRows->count(),
            );

            return $this->redirectWithFiltersForLedgerSync($validated)->with([
                'success' => $message,
                'omnichannel_tools_action_result' => [
                    'action' => 'ledger_sync',
                    'execute' => false,
                    'drift_count' => $driftRows->count(),
                    'diagnostics' => $summary,
                    'message' => $message,
                ],
            ]);
        }

        $stats = $ledgerSync->syncScope($warehouseId, $itemId);
        $driftAfter = $reconcile->buildDriftRows($warehouseId, $itemId, null);

        $message = sprintf(
            'Ledger sync: %d pasangan diselaraskan (drift sebelum: %d, sesudah: %d). Dilewati gudang non-fisik: %d. Hanya on_order diubah — quantity fisik tidak disentuh.',
            $stats['synced'],
            $stats['drift_pairs'],
            $driftAfter->count(),
            $stats['skipped_non_physical'],
        );

        return $this->redirectWithFiltersForLedgerSync($validated)->with([
            'success' => $message,
            'omnichannel_tools_action_result' => [
                'action' => 'ledger_sync',
                'execute' => true,
                'applied' => $stats,
                'drift_count' => $driftAfter->count(),
                'diagnostics' => $diagnostics->summarize($warehouseId, $warehouseId !== null),
                'message' => $message,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function redirectWithFiltersForLedgerSync(array $validated): RedirectResponse
    {
        $warehouseId = $validated['warehouse_id'] ?? null;
        $limit = $validated['limit'] ?? null;
        if ($limit === null && $warehouseId !== null && $warehouseId !== '') {
            $limit = self::PREVIEW_DRIFT_DEFAULT_LIMIT;
        }
        if ($limit === null && ($validated['item_id'] ?? null) !== null && ($validated['item_id'] ?? '') !== '') {
            $limit = self::PREVIEW_DRIFT_DEFAULT_LIMIT;
        }

        return redirect()->route('omnichannel.tools.index', array_filter([
            'drift' => '1',
            'warehouse_id' => $warehouseId,
            'item_id' => $validated['item_id'] ?? null,
            'sku' => filled($validated['sku'] ?? null) ? trim((string) $validated['sku']) : null,
            'limit' => $limit,
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * @param  array{warehouse_id: ?int, item_id: ?int, limit: ?int}  $filters
     */
    private function wantsDriftPreview(array $filters): bool
    {
        if (($filters['drift'] ?? false) === true) {
            return true;
        }

        return $filters['warehouse_id'] !== null
            || $filters['item_id'] !== null
            || filled($filters['sku'] ?? null)
            || $filters['limit'] !== null;
    }

    /**
     * @return array{drift: bool, warehouse_id: ?int, item_id: ?int, sku: ?string, limit: ?int}
     */
    private function filtersFromRequest(Request $request): array
    {
        $sku = trim((string) $request->query('sku', ''));
        $driftParam = $request->query('drift');

        return [
            'drift' => $driftParam === '1' || $driftParam === 1 || $driftParam === true,
            'warehouse_id' => $this->parsePositiveInt($request->query('warehouse_id')),
            'item_id' => $this->parsePositiveInt($request->query('item_id')),
            'sku' => $sku !== '' ? $sku : null,
            'limit' => $this->parsePositiveInt($request->query('limit')),
        ];
    }

    /**
     * @param  array{warehouse_id: ?int, item_id: ?int, sku: ?string, limit: ?int}  $filters
     * @return Collection<int, object>
     */
    private function buildDriftRowsForFilters(
        OmnichannelOnOrderReconcileService $reconcile,
        array $filters,
        ?int $limit,
    ): Collection {
        $warehouseId = $filters['warehouse_id'];
        $sku = $filters['sku'] ?? null;
        $itemIdsFromSku = $sku !== null ? $this->resolveItemIdsFromSku($sku) : null;

        if ($itemIdsFromSku !== null && $itemIdsFromSku === []) {
            return collect();
        }

        if ($itemIdsFromSku !== null) {
            if (count($itemIdsFromSku) === 1) {
                return $reconcile->buildDriftRows($warehouseId, $itemIdsFromSku[0], $limit);
            }

            $rows = $reconcile->buildDriftRows($warehouseId, null, null)
                ->filter(fn ($row) => in_array((int) $row->item_id, $itemIdsFromSku, true))
                ->values();

            if ($limit !== null && $limit > 0) {
                $rows = $rows->take($limit)->values();
            }

            return $rows;
        }

        return $reconcile->buildDriftRows($warehouseId, $filters['item_id'], $limit);
    }

    /**
     * @return list<int>
     */
    private function resolveItemIdsFromSku(string $sku): array
    {
        $trimmed = trim($sku);
        if ($trimmed === '') {
            return [];
        }

        $prefix = str_replace(['%', '_'], ['\\%', '\\_'], $trimmed).'%';

        return Item::query()
            ->where('code', 'like', $prefix)
            ->orderBy('code')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    private function warehouseOptions(MarketplaceOnOrderActiveReservationSum $activeReservationSum): array
    {
        $ids = $activeReservationSum->physicalWarehouseIds();

        if ($ids === []) {
            return [];
        }

        $names = Addrbook::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name', 'id');

        $options = [];
        foreach ($ids as $id) {
            $name = trim((string) ($names[$id] ?? ''));
            $options[] = [
                'id' => $id,
                'label' => $name !== '' ? $name : 'Gudang #'.$id,
            ];
        }

        usort($options, fn (array $a, array $b) => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function redirectWithDriftFilters(array $validated): RedirectResponse
    {
        $sku = isset($validated['sku']) ? trim((string) $validated['sku']) : '';

        return redirect()->route('omnichannel.tools.index', array_filter([
            'drift' => '1',
            'warehouse_id' => $validated['warehouse_id'] ?? null,
            'sku' => $sku !== '' ? $sku : null,
            'limit' => $validated['limit'] ?? self::PREVIEW_DRIFT_DEFAULT_LIMIT,
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function redirectWithFilters(array $validated): RedirectResponse
    {
        return redirect()->route('omnichannel.tools.index', array_filter([
            'drift' => '1',
            'warehouse_id' => $validated['warehouse_id'] ?? null,
            'item_id' => $validated['item_id'] ?? null,
            'sku' => filled($validated['sku'] ?? null) ? trim((string) $validated['sku']) : null,
            'limit' => $validated['limit'] ?? null,
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * @return array{success: ?string, error: ?string}
     */
    private function flashFromSession(): array
    {
        return [
            'success' => session('success'),
            'error' => session('error'),
        ];
    }

    /**
     * @param  array<string, int|float|string|null>  $summary
     */
    private function emptyLedgerHint(array $summary): ?string
    {
        if ((float) ($summary['reservation_qty_active_sum'] ?? 0) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
            && (int) ($summary['open_orders_without_reservation_rows'] ?? 0) > 0) {
            return sprintf(
                'Ledger ≈0 reservasi aktif tetapi %d order terbuka tanpa baris reservasi — reconcile tidak bisa mengisi on_order dari order saja. Jalankan backfill terlebih dahulu.',
                (int) $summary['open_orders_without_reservation_rows'],
            );
        }

        return null;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function presentDriftRows(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $items = Item::query()
            ->whereIn('id', $rows->pluck('item_id')->unique()->all())
            ->get()
            ->keyBy('id');
        $warehouses = Addrbook::query()
            ->whereIn('id', $rows->pluck('warehouse_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($rows as $row) {
            /** @var Item|null $item */
            $item = $items->get($row->item_id);
            /** @var Addrbook|null $warehouse */
            $warehouse = $warehouses->get($row->warehouse_id);

            $out[] = [
                'item_id' => $row->item_id,
                'item_code' => $row->item_code,
                'item_show_url' => $item?->showUrl(),
                'warehouse_id' => $row->warehouse_id,
                'warehouse_name' => $warehouse?->name,
                'warehouse_url' => $warehouse?->transactionsUrl(),
                'physical_qty' => $this->fmt($row->physical_qty ?? 0),
                'current_on_order' => $this->fmt($row->current_on_order),
                'target_on_order' => $this->fmt($row->target_on_order),
                'delta' => $this->fmt($row->delta),
                'delta_negative' => $row->delta < -OmnichannelOnOrderJubelioAuditService::QTY_EPSILON,
                'requires_force' => $row->requires_force,
                'stale_reservation_qty' => $row->stale_reservation_qty > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
                    ? $this->fmt($row->stale_reservation_qty)
                    : null,
                'cancelled_reservation_qty' => $row->cancelled_reservation_qty > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
                    ? $this->fmt($row->cancelled_reservation_qty)
                    : null,
            ];
        }

        return $out;
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    private function fmt(float $n): string
    {
        if (abs($n - round($n)) < OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
            return (string) (int) round($n);
        }

        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
