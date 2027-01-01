<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Omnichannel;
use App\Services\Marketplace\OmnichannelOnOrderItemsQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class OmnichannelOnOrderItemsController extends Controller
{
    public function index(Request $request, OmnichannelOnOrderItemsQuery $query): View
    {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $filters = $query->parseFilters($request);
        $tableReady = $query->tableReady();
        $rows = null;
        $stats = [
            'reservation_lines' => 0,
            'total_qty' => 0.0,
            'distinct_items' => 0,
            'distinct_orders' => 0,
        ];
        $warehouseOptions = [];
        $paymentCounts = ['all' => 0, 'unpaid' => 0];
        /** @var Collection<int, string> $itemShowUrlById */
        $itemShowUrlById = collect();

        if ($tableReady) {
            $stats = $query->stats($filters);
            $paymentCounts = $query->paymentCounts($filters);
            $rows = $query->paginate($filters);
            $warehouseOptions = $query->warehouseFilterOptions();

            $itemIds = collect($rows->items())->pluck('item_id')->map(fn ($id) => (int) $id)->unique()->filter();
            if ($itemIds->isNotEmpty()) {
                $itemShowUrlById = Item::query()
                    ->whereIn('id', $itemIds)
                    ->get()
                    ->mapWithKeys(fn (Item $item) => [$item->id => $item->showUrl()]);
            }
        }

        return view('omnichannel.on-order-items', [
            'filters' => $filters,
            'tableReady' => $tableReady,
            'rows' => $rows,
            'stats' => $stats,
            'warehouseOptions' => $warehouseOptions,
            'paymentCounts' => $paymentCounts,
            'itemShowUrlById' => $itemShowUrlById,
        ]);
    }
}
