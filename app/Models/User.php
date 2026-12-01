<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\FillsProductionColumnDefaults;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use FillsProductionColumnDefaults, HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    use \Spatie\Permission\Traits\HasRoles {
        hasPermissionTo as protected spatieHasPermissionTo;
        hasAnyPermission as protected spatieHasAnyPermission;
        hasAllPermissions as protected spatieHasAllPermissions;
        hasRole as protected spatieHasRole;
        hasAnyRole as protected spatieHasAnyRole;
        checkPermissionTo as protected spatieCheckPermissionTo;
    }

    /**
     * The one and only superadmin account. This user bypasses all ACL and location filters.
     */
    public const SUPERADMIN_ID = 1;

    public static function isSuperadmin(?self $user): bool
    {
        return $user !== null && $user->id === self::SUPERADMIN_ID;
    }

    public static function needsStaffChecklist(?self $user): bool
    {
        return $user !== null && ! self::isSuperadmin($user);
    }

    /**
     * User ID 1 is the one and only superadmin.
     */
    public function getIsSuperadminAttribute(): bool
    {
        return self::isSuperadmin($this);
    }

    /**
     * Permissions are stored on the web guard (session UI); Sanctum API uses the same rows.
     */
    public function getDefaultGuardName(): string
    {
        return 'web';
    }

    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieHasPermissionTo($permission, $guardName);
    }

    public function checkPermissionTo($permission, $guardName = null): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieCheckPermissionTo($permission, $guardName);
    }

    public function hasAnyPermission(...$permissions): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieHasAnyPermission(...$permissions);
    }

    public function hasAllPermissions(...$permissions): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieHasAllPermissions(...$permissions);
    }

    public function hasRole($roles, ?string $guard = null): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieHasRole($roles, $guard);
    }

    public function hasAnyRole(...$roles): bool
    {
        if ($this->is_superadmin) {
            return true;
        }

        return $this->spatieHasAnyRole(...$roles);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'active',
        'location_id',
        'all_omnichannel_warehouses',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'active' => 'boolean',
        ];
    }

    /**
     * Null/missing means legacy default: all mapped gudang (incl. unmapped order queue).
     */
    protected function allOmnichannelWarehouses(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value, array $attributes): bool {
                if (! array_key_exists('all_omnichannel_warehouses', $attributes) || $attributes['all_omnichannel_warehouses'] === null) {
                    return true;
                }

                return filter_var($attributes['all_omnichannel_warehouses'], FILTER_VALIDATE_BOOLEAN);
            },
            set: fn (mixed $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        );
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function preferences()
    {
        return $this->hasMany(UserPreference::class);
    }

    public function staffRoles(): BelongsToMany
    {
        return $this->belongsToMany(StaffRole::class, 'staff_role_user', 'user_id', 'staff_role_id')
            ->withTimestamps()
            ->orderBy('staff_roles.sort_order');
    }

    public function omnichannelWarehouses(): BelongsToMany
    {
        return $this->belongsToMany(Addrbook::class, 'user_omnichannel_warehouses', 'user_id', 'warehouse_id')
            ->withTimestamps()
            ->orderBy('customers.name');
    }

    public static function getPermissions(): array
    {
        return [
            'view' => 'users-list',
            'create' => 'users-create',
            'edit' => 'users-edit',

            // Roles
            'roles-view' => 'users-roles-list',
            'roles-create' => 'users-roles-create',
            'roles-edit' => 'users-roles-edit',
            'roles-delete' => 'users-roles-delete',

            // Permissions
            'permissions-view' => 'users-permissions-list',
            'permissions-generate' => 'users-permissions-generate',

            // Operational staff roles (checklist assignment)
            'staff-roles-view' => 'users-staff-roles-view',
            'staff-roles-edit' => 'users-staff-roles-edit',

            'omnichannel-warehouses-edit' => 'users-omnichannel-warehouses-edit',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Users cannot be deleted. Ban the user instead.');
        });
    }
}
