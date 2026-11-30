<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Omnichannel;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Support\PermissionTableConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    /** Spatie role reserved for user id 1 — not assignable via the user form. */
    private const RESERVED_SUPERADMIN_ROLE = 'superadmin';

    public function index(Request $request)
    {
        Gate::authorize(User::getPermissions()['view']);

        $status = $request->query('status', 'active');
        $search = trim((string) $request->query('q', ''));

        $query = User::with(['location', 'roles'])
            ->when($status === 'active', fn ($q) => $q->where('active', true))
            ->when($status === 'banned', fn ($q) => $q->where('active', false))
            ->when($search !== '', fn ($q) => $q->where(function ($sq) use ($search) {
                $sq->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            }));

        return view('users.index', [
            'users' => $query->latest()->paginate(30)->withQueryString(),
            'filters' => ['status' => $status, 'q' => $search],
            'can' => [
                'create_user' => request()->user()?->can(User::getPermissions()['create']) ?? false,
                'edit_user' => request()->user()?->can(User::getPermissions()['edit']) ?? false,
                'edit_role' => request()->user()?->can(User::getPermissions()['roles-edit']) ?? false,
                'edit_location' => request()->user()?->can(Location::getPermissions()['edit']) ?? false,
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function create()
    {
        Gate::authorize(User::getPermissions()['create']);

        return view('users.create', [
            'locations' => Location::all(),
            'roles' => $this->rolesForUserAssignment(),
            'staffRoles' => $this->staffRolesForAssignment(),
            'canAssignStaffRoles' => $this->canAssignStaffRoles(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize(User::getPermissions()['create']);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'role' => $this->assignableRoleValidationRules(),
            'location_id' => $this->locationIdValidationRules(),
            'active' => 'boolean',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'username' => $data['username'],
            'password' => bcrypt($data['password']),
            'location_id' => $this->normalizedLocationId($data['location_id'] ?? null),
            'active' => $data['active'] ?? true,
        ]);
        $user->syncRoles([$data['role']]);
        $this->syncStaffRolesIfAllowed($request, $user);

        return redirect()->route('users.index')->with('success', 'User created.');
    }

    public function edit(User $user, MarketplaceWebhookShopWarehouseResolver $shopResolver)
    {
        Gate::authorize(User::getPermissions()['edit']);

        $user->load(['roles', 'staffRoles', 'omnichannelWarehouses']);

        return view('users.edit', [
            'editUser' => $user,
            'userRoles' => $user->roles->pluck('name'),
            'locations' => Location::all(),
            'roles' => $this->rolesForUserAssignment(),
            'staffRoles' => $this->staffRolesForAssignment(),
            'assignedStaffRoleIds' => old('staff_role_ids', $user->staffRoles->pluck('id')->all()),
            'canAssignStaffRoles' => $this->canAssignStaffRoles(),
            'omnichannelWarehouseOptions' => $shopResolver->warehouseOptions(),
            'assignedOmnichannelWarehouseIds' => old(
                'omnichannel_warehouse_ids',
                $user->omnichannelWarehouses->pluck('id')->all(),
            ),
            'canAssignOmnichannelWarehouses' => $this->canAssignOmnichannelWarehouses(),
        ]);
    }

    public function update(Request $request, User $user)
    {
        Gate::authorize(User::getPermissions()['edit']);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users,username,'.$user->id,
            'password' => 'nullable|string|min:8|confirmed',
            'role' => $this->assignableRoleValidationRules(),
            'location_id' => $this->locationIdValidationRules(),
            'active' => 'boolean',
        ]);

        $updates = [
            'name' => $data['name'],
            'username' => $data['username'],
            'location_id' => $this->normalizedLocationId($data['location_id'] ?? null),
        ];

        if (! $user->is_superadmin && $user->id !== Auth::id()) {
            $updates['active'] = $data['active'] ?? true;
        }

        $user->update($updates);

        if (filled($data['password'] ?? null)) {
            $user->update(['password' => bcrypt($data['password'])]);
        }
        $user->syncRoles([$data['role']]);
        $this->syncStaffRolesIfAllowed($request, $user);
        $this->syncOmnichannelWarehousesIfAllowed($request, $user);

        return redirect()->route('users.index')->with('success', 'User updated.');
    }

    public function ban(User $user)
    {
        Gate::authorize(User::getPermissions()['edit']);

        if ($user->is_superadmin) {
            return redirect()->route('users.index')->with('error', 'The superadmin account cannot be banned.');
        }

        if ($user->id === Auth::id()) {
            return redirect()->route('users.index')->with('error', 'You cannot ban your own account.');
        }

        if (! $user->active) {
            return redirect()->route('users.index')->with('error', 'User is already banned.');
        }

        $user->update(['active' => false]);

        return redirect()->route('users.index')->with('success', 'User banned.');
    }

    public function unban(User $user)
    {
        Gate::authorize(User::getPermissions()['edit']);

        if ($user->active) {
            return redirect()->route('users.index')->with('error', 'User is already active.');
        }

        $user->update(['active' => true]);

        return redirect()->route('users.index')->with('success', 'User unbanned.');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Role>
     */
    private function rolesForUserAssignment()
    {
        return Role::query()
            ->where('name', '!=', self::RESERVED_SUPERADMIN_ROLE)
            ->orderBy('name')
            ->get();
    }

    /**
     * @return list<\Illuminate\Contracts\Validation\ValidationRule|string>
     */
    private function assignableRoleValidationRules(): array
    {
        return [
            'required',
            Rule::notIn([self::RESERVED_SUPERADMIN_ROLE]),
            Rule::exists(PermissionTableConfig::rolesTable(), 'name'),
        ];
    }

    private function canAssignStaffRoles(): bool
    {
        return request()->user()?->can(User::getPermissions()['staff-roles-edit']) ?? false;
    }

    private function canAssignOmnichannelWarehouses(): bool
    {
        $user = request()->user();
        if ($user === null) {
            return false;
        }

        $userPerms = User::getPermissions();
        $omniPerms = Omnichannel::getPermissions();

        return $user->can($userPerms['omnichannel-warehouses-edit'])
            || $user->can($omniPerms['orders-scope-edit']);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, StaffRole>
     */
    private function staffRolesForAssignment()
    {
        return StaffRole::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'description']);
    }

    private function syncStaffRolesIfAllowed(Request $request, User $user): void
    {
        if (! $this->canAssignStaffRoles()) {
            return;
        }

        $data = $request->validate([
            'staff_role_ids' => 'nullable|array',
            'staff_role_ids.*' => 'integer|exists:staff_roles,id',
        ]);

        $user->staffRoles()->sync($data['staff_role_ids'] ?? []);
    }

    private function syncOmnichannelWarehousesIfAllowed(Request $request, User $user): void
    {
        if (! $this->canAssignOmnichannelWarehouses()) {
            return;
        }

        if (! Schema::hasColumn('users', 'all_omnichannel_warehouses')) {
            return;
        }

        $mappedIds = array_map('intval', array_keys(app(MarketplaceWebhookShopWarehouseResolver::class)->warehouseOptions()));

        $data = $request->validate([
            'all_omnichannel_warehouses' => 'nullable|boolean',
            'omnichannel_warehouse_ids' => 'nullable|array',
            'omnichannel_warehouse_ids.*' => ['integer', Rule::in($mappedIds)],
        ]);

        $allWarehouses = filter_var($data['all_omnichannel_warehouses'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $user->update(['all_omnichannel_warehouses' => $allWarehouses]);

        if ($allWarehouses || ! Schema::hasTable('user_omnichannel_warehouses')) {
            $user->omnichannelWarehouses()->sync([]);

            return;
        }

        $ids = collect($data['omnichannel_warehouse_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && in_array($id, $mappedIds, true))
            ->unique()
            ->values()
            ->all();

        $user->omnichannelWarehouses()->sync($ids);
    }

    /**
     * Unrestricted location access: NULL when the column allows it (greenfield FK installs,
     * SQLite tests); legacy Crystal MySQL uses NOT NULL DEFAULT 0 with no FK.
     */
    private function normalizedLocationId(mixed $locationId): ?int
    {
        $unrestricted = $this->unrestrictedLocationIdValue();

        if ($locationId === null || $locationId === '') {
            return $unrestricted;
        }

        $id = (int) $locationId;

        return $id > 0 ? $id : $unrestricted;
    }

    private function unrestrictedLocationIdValue(): ?int
    {
        return $this->usersLocationIdAllowsNull() ? null : 0;
    }

    private function usersLocationIdAllowsNull(): bool
    {
        static $allowsNull;

        if ($allowsNull !== null) {
            return $allowsNull;
        }

        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return $allowsNull = true;
        }

        if (! Schema::hasColumn('users', 'location_id')) {
            return $allowsNull = true;
        }

        $column = collect(Schema::getConnection()->getSchemaBuilder()->getColumns('users'))
            ->firstWhere('name', 'location_id');

        return $allowsNull = $column !== null && ($column['nullable'] ?? false);
    }

    /**
     * @return list<\Illuminate\Contracts\Validation\ValidationRule|string>
     */
    private function locationIdValidationRules(): array
    {
        return [
            'nullable',
            'integer',
            'min:0',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }

                $id = (int) $value;
                if ($id <= 0) {
                    return;
                }

                if (! Location::whereKey($id)->exists()) {
                    $fail('The selected location is invalid.');
                }
            },
        ];
    }
}
