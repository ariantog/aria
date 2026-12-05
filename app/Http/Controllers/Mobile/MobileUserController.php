<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Jubelio;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Services\UserPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileUserController extends Controller
{
    public function show(Request $request, UserPreferenceService $preferences): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['roles', 'permissions', 'location']);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'active' => (bool) $user->active,
                'location_id' => $user->location_id,
                'two_factor' => $user->hasEnabledTwoFactorAuthentication(),
                'roles' => $user->roles->pluck('name')->values()->all(),
                'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
            ],
            'mobile_actions' => $this->mobileActions($user),
            'preferences' => MobilePreferencesController::preferencePayload($user, $preferences),
        ]);
    }

    /**
     * @return list<string>
     */
    private function mobileActions(\App\Models\User $user): array
    {
        $perms = Transaction::getPermissions();
        $actions = [];

        if ($user->can($perms['type-sell']) || $user->can($perms['create'])) {
            $actions[] = 'sell';
            $actions[] = 'pos';
        }
        if ($user->can($perms['type-buy']) || $user->can($perms['create'])) {
            $actions[] = 'buy';
        }
        if ($user->can($perms['type-cash-in'])) {
            $actions[] = 'cash_in';
        }
        if ($user->can($perms['type-cash-out'])) {
            $actions[] = 'cash_out';
        }
        if ($user->can($perms['type-transfer'])) {
            $actions[] = 'transfer';
        }
        if ($user->can($perms['type-move'])) {
            $actions[] = 'move';
        }

        if ($user->can(Jubelio::getPermissions()['view'])) {
            $actions[] = 'scan_resi';
        }

        if ($user->can(Omnichannel::getPermissions()['orders'])) {
            $actions[] = 'scan_omnichannel_awb';
        }

        return array_values(array_unique($actions));
    }
}
