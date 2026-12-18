<?php

use App\Services\Marketplace\OmnichannelBulkAwbSelectionGuard;

it('allows single-row bulk selection on client', function () {
    expect(OmnichannelBulkAwbSelectionGuard::clientSelectionAllowsBulk([
        ['page_index' => 3, 'shipping_agent' => 'JNE'],
    ]))->toBeTrue();
});

it('requires contiguous page indices and matching agents for multi bulk', function () {
    expect(OmnichannelBulkAwbSelectionGuard::clientSelectionAllowsBulk([
        ['page_index' => 0, 'shipping_agent' => 'JNE'],
        ['page_index' => 1, 'shipping_agent' => 'Anteraja'],
    ]))->toBeFalse();

    expect(OmnichannelBulkAwbSelectionGuard::clientSelectionAllowsBulk([
        ['page_index' => 0, 'shipping_agent' => 'JNE'],
        ['page_index' => 2, 'shipping_agent' => 'JNE'],
    ]))->toBeFalse();

    expect(OmnichannelBulkAwbSelectionGuard::clientSelectionAllowsBulk([
        ['page_index' => 0, 'shipping_agent' => ' JNE '],
        ['page_index' => 1, 'shipping_agent' => 'jne'],
    ]))->toBeTrue();

    expect(OmnichannelBulkAwbSelectionGuard::clientSelectionAllowsBulk([
        ['page_index' => 0, 'shipping_agent' => ''],
        ['page_index' => 1, 'shipping_agent' => ''],
    ]))->toBeTrue();
});

it('rejects server bulk when page indices missing or not contiguous', function () {
    expect(OmnichannelBulkAwbSelectionGuard::serverBulkSelectionError([
        ['channel' => 'shopee', 'order_ref' => 'A'],
        ['channel' => 'shopee', 'order_ref' => 'B'],
    ]))->toBe(OmnichannelBulkAwbSelectionGuard::BULK_DENIED_MESSAGE);

    expect(OmnichannelBulkAwbSelectionGuard::serverBulkSelectionError([
        ['channel' => 'shopee', 'order_ref' => 'A', 'page_index' => 0],
        ['channel' => 'shopee', 'order_ref' => 'B', 'page_index' => 2],
    ]))->toBe(OmnichannelBulkAwbSelectionGuard::BULK_DENIED_MESSAGE);
});