<?php

use App\Models\Jubelio;
use App\Models\Jubelioorder;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::findOrCreate(Jubelio::getPermissions()['view'], 'web');
    Permission::findOrCreate(Omnichannel::getPermissions()['tools'], 'web');
});

function jubelioNonSuperadminUser(): User
{
    $user = User::factory()->create();
    if ($user->id === User::SUPERADMIN_ID) {
        $user = User::factory()->create();
    }

    expect($user->id)->not->toBe(User::SUPERADMIN_ID);

    return $user;
}

function jubelioQueueMaintainerUser(): User
{
    $user = jubelioNonSuperadminUser();
    $user->givePermissionTo([
        Jubelio::getPermissions()['view'],
        Omnichannel::getPermissions()['tools'],
    ]);

    return $user;
}

it('hand off pending native invoice jubelio row so native queue unblock', function () {
    $user = jubelioQueueMaintainerUser();
    $invoice = 'SP-261202SD99NR9S';

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'maintainer-handoff-1',
        'source' => 1,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'run_count' => 2,
    ]);

    $guard = app(MarketplaceSellPostGuard::class);
    expect($guard->jubelioQueueBlocksNative($invoice))->toBeFalse();

    $this->actingAs($user)
        ->post(route('jubelio.hand-off-native', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->status)->toBe(2)
        ->and($order->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED)
        ->and($order->error)->toContain(JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED)
        ->and($order->run_count)->toBe(3)
        ->and($guard->jubelioQueueBlocksNative($invoice))->toBeFalse()
        ->and(Transaction::where('invoice', $invoice)->count())->toBe(0);
});

it('forbids hand off without omnichannel tools permission', function () {
    $viewer = jubelioNonSuperadminUser();
    $viewer->givePermissionTo(Jubelio::getPermissions()['view']);

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'maintainer-forbidden',
        'source' => 1,
        'invoice' => 'SP-FORBIDDEN-HANDOFF',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $this->actingAs($viewer)
        ->post(route('jubelio.hand-off-native', $order))
        ->assertForbidden();
});

it('shows maintainer section on jubelio show for omnichannel tools', function () {
    $user = jubelioQueueMaintainerUser();

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'maintainer-show',
        'source' => 1,
        'invoice' => 'SP-SHOW-MAINTAINER',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('jubelio.show', $order))
        ->assertSuccessful()
        ->assertSee('data-testid="jubelio-queue-maintainer"', false)
        ->assertSee('data-testid="jubelio-hand-off-native"', false);
});

it('updates queue maintainer columns when confirmed via form', function () {
    $user = jubelioQueueMaintainerUser();

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'maintainer-form',
        'source' => 1,
        'invoice' => 'SP-FORM-UPDATE',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'error_type' => 0,
        'error' => 'stale',
    ]);

    $this->actingAs($user)
        ->post(route('jubelio.queue-maintainer', $order), [
            'status' => 2,
            'error_type' => JubelioOrderSyncStatus::ERROR_SKIPPED,
            'error' => JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->status)->toBe(2)
        ->and($order->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED);
});