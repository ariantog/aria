<?php

use App\Models\User;

it('renders session success flash with dismiss hooks that work before Alpine', function () {
    $user = User::factory()->create(['id' => 1]);

    $this->actingAs($user)
        ->withSession(['success' => 'Cash Out records created.'])
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertSee('data-app-flash', false)
        ->assertSee('data-testid="app-flash-success"', false)
        ->assertSee('data-testid="app-flash-dismiss"', false)
        ->assertSee('onclick="window.ariaDismissFlash(this)"', false)
        ->assertSee('data-testid="mobile-menu-toggle"', false)
        ->assertSee('onclick="window.ariaToggleMobileSidebar()"', false)
        ->assertSee('Cash Out records created.', false);
});