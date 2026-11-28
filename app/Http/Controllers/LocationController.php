<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLocationRequest;
use App\Http\Requests\UpdateLocationRequest;
use App\Models\Addrbook;
use App\Models\Location;
use App\Support\LikeSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LocationController extends Controller
{
    public function index()
    {
        Gate::authorize(Location::getPermissions()['view']);

        $query = Location::query()->withCount('customers');

        if ($search = request('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        if (request()->wantsJson() || request()->has('json') || request()->ajax()) {
            return $query->limit(20)->get(['id', 'name']);
        }

        return view('locations.index', [
            'locations' => $query->latest()->paginate(50)->withQueryString(),
            'can' => [
                'create_location' => request()->user()?->can(Location::getPermissions()['create']) ?? false,
                'edit_location' => request()->user()?->can(Location::getPermissions()['edit']) ?? false,
                'delete_location' => request()->user()?->can(Location::getPermissions()['delete']) ?? false,
            ],
        ]);
    }

    public function create()
    {
        Gate::authorize(Location::getPermissions()['create']);

        return view('locations.create');
    }

    public function store(StoreLocationRequest $request)
    {
        Gate::authorize(Location::getPermissions()['create']);

        Location::create($request->validated());

        return redirect()->route('locations.index')->with('success', 'Location created successfully.');
    }

    public function edit(Location $location)
    {
        Gate::authorize(Location::getPermissions()['edit']);

        return view('locations.edit', [
            'location' => $location,
        ]);
    }

    public function update(UpdateLocationRequest $request, Location $location)
    {
        Gate::authorize(Location::getPermissions()['edit']);

        $location->update($request->validated());

        return redirect()->route('locations.index')->with('success', 'Location updated successfully.');
    }

    public function destroy(Location $location)
    {
        Gate::authorize(Location::getPermissions()['delete']);

        $location->delete();

        return redirect()->route('locations.index')->with('success', 'Location deleted successfully.');
    }

    public function customers(Location $location)
    {
        Gate::authorize(Location::getPermissions()['edit']);

        $search = trim((string) request()->query('q', ''));
        $linkedSearch = trim((string) request()->query('linked_q', ''));

        $assignedBase = $location->customers()->withoutLedgers();
        $assignedTotal = (clone $assignedBase)->count();

        $assignedQuery = (clone $assignedBase)->orderBy('name');
        if ($linkedSearch !== '') {
            if (ctype_digit($linkedSearch)) {
                $assignedQuery->where('customers.id', (int) $linkedSearch);
            } else {
                $pattern = LikeSearch::contains($linkedSearch);
                $assignedQuery->where(function ($q) use ($pattern) {
                    $q->where('name', 'like', $pattern)
                        ->orWhere('phone', 'like', $pattern);
                });
            }
        }
        $assigned = $assignedQuery->get();

        $linkedIds = (clone $assignedBase)->pluck('customers.id');

        $candidates = collect();
        if ($search !== '') {
            $pattern = LikeSearch::contains($search);
            $candidates = Addrbook::query()
                ->withoutLedgers()
                ->whereNotIn('id', $linkedIds)
                ->where(function ($q) use ($pattern, $search) {
                    if (ctype_digit($search)) {
                        $q->where('id', (int) $search);
                    } else {
                        $q->where('name', 'like', $pattern)
                            ->orWhere('phone', 'like', $pattern);
                    }
                })
                ->orderBy('name')
                ->limit(20)
                ->get();
        }

        return view('locations.customers', [
            'location' => $location,
            'assigned' => $assigned,
            'assignedTotal' => $assignedTotal,
            'candidates' => $candidates,
            'filters' => [
                'q' => $search,
                'linked_q' => $linkedSearch,
            ],
        ]);
    }

    public function attachAddrbook(Request $request, Location $location)
    {
        Gate::authorize(Location::getPermissions()['edit']);

        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
        ]);

        $addrbook = Addrbook::query()->findOrFail($data['customer_id']);

        if (Addrbook::typeIsLedger((int) $addrbook->type)) {
            return redirect()
                ->route('locations.customers', $location)
                ->with('error', 'Ledger accounts cannot be linked to a location.');
        }

        $location->customers()->syncWithoutDetaching([$addrbook->id]);

        return redirect()
            ->route('locations.customers', $location)
            ->with('success', 'Contact linked to location.');
    }

    public function detachAddrbook(Location $location, Addrbook $addrbook)
    {
        Gate::authorize(Location::getPermissions()['edit']);

        $location->customers()->detach($addrbook->id);

        return redirect()
            ->route('locations.customers', $location)
            ->with('success', 'Contact removed from location.');
    }
}
