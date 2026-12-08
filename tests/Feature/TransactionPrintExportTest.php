<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\TransactionInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    config([
        'core-nation.invoice_path' => storage_path('app/testing-invoices/'),
        'core-nation.invoice_url' => 'https://invoice.test/',
    ]);
    File::ensureDirectoryExists(config('core-nation.invoice_path'));
});

afterEach(function () {
    File::deleteDirectory(storage_path('app/testing-invoices'));
});

it('generates the receipt pdf and serves it inline', function () {
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS OFFLINE']);
    $receiver = Addrbook::factory()->customer()->create();
    $transaction = Transaction::factory()->create([
        'invoice' => '615922',
        'sender_id' => $sender->id,
        'receiver_id' => $receiver->id,
        'total' => -934_700,
        'total_items' => 4,
    ]);
    $item = Item::factory()->create(['name' => 'LANA TOP - LILAC', 'code' => 'AJDCA2302510L']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 299_900,
        'discount' => 20,
        'total' => 239_920,
    ]);

    $service = app(TransactionInvoiceService::class);
    $fileName = $service->receiptFileName($transaction);

    $this->actingAs($this->user)
        ->get(route('transactions.receipt', $transaction))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect(File::exists($service->invoiceDiskPath($fileName)))->toBeTrue();
});

it('serves transactions id receipt route using sku in the 58mm pdf view', function () {
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS OFFLINE']);
    $receiver = Addrbook::factory()->customer()->create();
    $transaction = Transaction::factory()->create([
        'invoice' => '615923',
        'sender_id' => $sender->id,
        'receiver_id' => $receiver->id,
        'total' => -934_700,
    ]);
    $item = Item::factory()->create([
        'name' => 'RUNNING SHORTS - BLACK - M',
        'code' => 'AJD-RS-BLK-M',
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 299_900,
        'total' => 239_920,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.receipt', $transaction))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $transaction->load(['details.item', 'sender']);
    $branding = app(\App\Services\InvoiceBrandingService::class)->forTransaction($transaction);
    $html = view('transactions.pdf.receipt', compact('transaction', 'branding'))->render();

    expect($html)
        ->toContain('AJD-RS-BLK-M')
        ->not->toContain('RUNNING SHORTS - BLACK');
});

it('renders the receipt pdf blade with item sku in line column', function () {
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS OFFLINE']);
    $transaction = Transaction::factory()->create([
        'invoice' => '615922',
        'sender_id' => $sender->id,
        'total' => -934_700,
        'total_items' => 4,
    ]);
    $item = Item::factory()->create(['name' => 'LANA TOP - LILAC', 'code' => 'AJDCA2302510L']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 299_900,
        'discount' => 20,
        'total' => 239_920,
    ]);
    $transaction->load(['details.item', 'sender']);
    $branding = app(\App\Services\InvoiceBrandingService::class)->forTransaction($transaction);

    $html = view('transactions.pdf.receipt', compact('transaction', 'branding'))->render();

    expect($html)
        ->toContain('58mm auto')
        ->toContain('615922')
        ->toContain('Store - CITOS OFFLINE')
        ->toContain('AJDCA2302510L')
        ->not->toContain('LANA TOP - LILAC')
        ->toContain('TOTAL:')
        ->toContain('934.700');
});

it('renders the dot matrix print page with item view columns and signature blocks', function () {
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'Warehouse Staff']);
    $receiver = Addrbook::factory()->customer()->create(['name' => 'Customer One']);
    $item = Item::factory()->create(['name' => 'Printed Shirt', 'code' => 'SKU-PRINT-01']);
    $transaction = Transaction::factory()->create([
        'invoice' => 'PRT-001',
        'sender_id' => $sender->id,
        'receiver_id' => $receiver->id,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 50_000,
        'discount' => 10,
        'total' => 90_000,
    ]);

    $response = $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => 0,
            'barcode' => 1,
            'sku' => 1,
            'name' => 1,
        ]));

    $response
        ->assertOk()
        ->assertSee('Printed Shirt', false)
        ->assertSee('SKU-PRINT-01', false)
        ->assertSee('Disc(%)', false)
        ->assertSee('Mengetahui', false)
        ->assertSee('Pemberi', false)
        ->assertSee('Penerima', false)
        ->assertSee('Warehouse Staff', false)
        ->assertSee('Customer One', false)
        ->assertSee('css/print.css', false);

    expect($response->headers->get('cache-control'))->toContain('no-store');
});

it('does not treat a legacy invoice pdf filename as current after the transaction row changes', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'RESTORED-INV']);
    $service = app(TransactionInvoiceService::class);
    File::put($service->invoiceDiskPath('invoice_'.$transaction->id.'.pdf'), '%PDF-1.4 stale');

    expect($service->invoicePdfExists($transaction))->toBeFalse();

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('Save to PDF', false)
        ->assertDontSee('View PDF', false);
});

it('renders the dot matrix print page for the current transaction after stale browser cache keys', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'CURRENT-PRINT']);
    $item = Item::factory()->create(['name' => 'Current Restore Shirt', 'code' => 'CUR-RESTORE']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'v' => $transaction->updated_at?->timestamp,
        ]))
        ->assertOk()
        ->assertSee('CURRENT-PRINT', false)
        ->assertSee('Current Restore Shirt', false);
});

it('shows grand total below subtotal on print invoice instead of header meta', function () {
    $transaction = Transaction::factory()->create([
        'invoice' => 'PRT-TOTAL',
        'discount' => 5,
        'adjustment' => -250,
        'total' => -128_000,
        'total_items' => 1,
    ]);
    $item = Item::factory()->create(['name' => 'Invoice Shirt', 'code' => 'SKU-TOTAL-01']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 135_000,
        'discount' => 0,
        'total' => 135_000,
    ]);

    $response = $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => 0,
            'barcode' => 0,
            'sku' => 0,
            'name' => 1,
        ]))
        ->assertOk();

    $html = $response->getContent();

    expect($html)
        ->not->toContain('<tr><td>Total</td><td>')
        ->toContain('Subtotal')
        ->toContain('Grand Total')
        ->and(strpos($html, 'Subtotal'))->toBeLessThan(strpos($html, 'Grand Total'));
});

it('generates invoice pdf with item view columns from request', function () {
    $item = Item::factory()->create(['name' => 'PDF Shirt', 'code' => 'SKU-PDF-01']);
    $transaction = Transaction::factory()->create([
        'invoice' => 'PDF-COLS',
        'real_total' => 90_000,
        'total' => 90_000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 100_000,
        'discount' => 10,
        'total' => 90_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.pdf.store', $transaction), [
            'image' => 0,
            'barcode' => 0,
            'sku' => 1,
            'name' => 1,
        ])
        ->assertRedirect(route('transactions.show', $transaction));

    $html = view('transactions.pdf.invoice', [
        'transaction' => $transaction->load('details.item'),
        'typeLabel' => $transaction->getTypeLabel(),
        'branding' => app(\App\Services\InvoiceBrandingService::class)->forTransaction($transaction),
        'itemView' => \App\Support\TransactionItemViewOptions::fromRequest(new \Illuminate\Http\Request([
            'image' => 0,
            'barcode' => 0,
            'sku' => 1,
            'name' => 1,
        ])),
    ])->render();

    expect($html)->toContain('SKU-PDF-01')->toContain('PDF Shirt');
});

it('shows save to pdf on transaction detail when no pdf exists', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'PDF-NEW']);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('Save to PDF', false)
        ->assertDontSee('View PDF', false);
});

it('shows view pdf on transaction detail when pdf already exists', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'PDF-EXISTS']);
    $service = app(TransactionInvoiceService::class);
    File::put($service->invoiceDiskPath($service->invoiceFileName($transaction)), '%PDF-1.4 fake');

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('View PDF', false)
        ->assertSee('Regenerate PDF', false)
        ->assertSee(route('transactions.pdf.show', $transaction), false)
        ->assertDontSee('Save to PDF', false);
});

it('serves invoice pdf via app route', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'PDF-SERVE']);
    $service = app(TransactionInvoiceService::class);
    File::put($service->invoiceDiskPath($service->invoiceFileName($transaction)), '%PDF-1.4 fake');

    $response = $this->actingAs($this->user)
        ->get(route('transactions.pdf.show', $transaction));

    $response
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect($response->headers->get('cache-control'))->toContain('no-store');
});

it('regenerates an existing invoice pdf', function () {
    $transaction = Transaction::factory()->create([
        'invoice' => 'PDF-REGEN',
        'real_total' => 25_000,
        'total' => 25_000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'quantity' => 1,
        'price' => 25_000,
        'total' => 25_000,
    ]);
    $service = app(TransactionInvoiceService::class);
    $service->createInvoicePdf($transaction);
    $filePath = $service->invoiceDiskPath($service->invoiceFileName($transaction));
    $mtimeBefore = File::lastModified($filePath);

    sleep(1);

    $this->actingAs($this->user)
        ->post(route('transactions.pdf.store', $transaction))
        ->assertRedirect(route('transactions.show', $transaction))
        ->assertSessionHas('success', 'Invoice PDF regenerated.');

    expect(File::lastModified($filePath))->toBeGreaterThan($mtimeBefore);
});

it('creates invoice pdf via save to pdf and shows view pdf', function () {
    $transaction = Transaction::factory()->create([
        'invoice' => 'PDF-SAVE',
        'real_total' => 25_000,
        'total' => 25_000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'quantity' => 1,
        'price' => 25_000,
        'total' => 25_000,
    ]);

    $this->actingAs($this->user)
        ->post(route('transactions.pdf.store', $transaction))
        ->assertRedirect(route('transactions.show', $transaction));

    $service = app(TransactionInvoiceService::class);
    $filePath = $service->invoiceDiskPath($service->invoiceFileName($transaction));
    expect(File::exists($filePath))->toBeTrue();

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('View PDF', false)
        ->assertDontSee('Save to PDF', false);
});

it('generates invoice pdf and redirects to whatsapp with cdn link', function () {
    $transaction = Transaction::factory()->create([
        'invoice' => 'WA-001',
        'real_total' => 50_000,
        'total' => 50_000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'quantity' => 1,
        'price' => 50_000,
        'total' => 50_000,
    ]);

    $response = $this->actingAs($this->user)->post(route('transactions.whatsapp', $transaction), [
        'phone' => '62812244226656',
    ]);

    $service = app(TransactionInvoiceService::class);
    $response->assertRedirect();
    expect($response->headers->get('Location'))
        ->toContain('https://wa.me/62812244226656')
        ->toContain(urlencode($service->invoicePublicUrl($service->invoiceFileName($transaction))));

    expect($service->invoicePdfExists($transaction))->toBeTrue();
});

it('reuses existing pdf for whatsapp without regenerating', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'WA-EXIST']);
    $service = app(TransactionInvoiceService::class);
    $filePath = $service->invoiceDiskPath($service->invoiceFileName($transaction));
    File::put($filePath, '%PDF-1.4 existing');
    $mtimeBefore = File::lastModified($filePath);

    sleep(1);

    $response = $this->actingAs($this->user)->post(route('transactions.whatsapp', $transaction), [
        'phone' => '62812244226656',
    ]);

    $response->assertRedirect();
    expect(File::lastModified($filePath))->toBe($mtimeBefore);
});

it('paginates the transactions index with per_page 100 by default', function () {
    Transaction::factory()->count(105)->create();

    $this->actingAs($this->user)
        ->get(route('transactions.index'))
        ->assertOk()
        ->assertSee('value="100"', false);
});

it('exports the current transactions page to excel', function () {
    Transaction::factory()->count(3)->create(['invoice' => 'EXP-001']);

    $response = $this->actingAs($this->user)->get(route('transactions.export'));

    $response->assertOk();
    expect($response->headers->get('content-type'))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('shows effective item display name on transaction detail when group uses legacy alias', function () {
    if (! Schema::hasColumn('item_group', 'alias')) {
        Schema::table('item_group', function ($table) {
            $table->string('alias')->nullable();
        });
    }

    $group = ItemGroup::factory()->create(['name' => 'CX90233-23']);
    DB::table('item_group')->where('id', $group->id)->update(['alias' => 'GROUP ALIAS NAME']);

    $warna = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_WARNA, 'code' => 'NAVY', 'name' => 'Navy']);
    $size = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'S']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'name' => 'ITEM DISPLAY NAME - NAVY - S',
        'code' => 'AJD-TX-SHOW-S',
    ]);
    $item->tags()->sync([$warna->id, $size->id]);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-ALIAS-NAME']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('GROUP ALIAS NAME - NAVY - S', false)
        ->assertDontSee('ITEM DISPLAY NAME - NAVY - S', false);
});

it('shows item description toggle and column on transaction detail', function () {
    $group = ItemGroup::factory()->create([
        'description' => 'GROUP DESC FOR TX SHOW',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'Desc Toggle Item',
        'code' => 'AJD-DESC-TOGGLE-M',
        'description' => 'LOCAL DESC FOR TX SHOW',
    ]);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-DESC-COL']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'price' => 214500,
        'total' => 214500,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('x-model="showDescription"', false)
        ->assertSee('LOCAL DESC FOR TX SHOW', false)
        ->assertDontSee('GROUP DESC FOR TX SHOW', false)
        ->assertSee('data-copy-col="desc"', false)
        ->assertSee('data-copy-value="214500"', false);
});

it('transaction detail description falls back to group when item description is empty', function () {
    $group = ItemGroup::factory()->create([
        'description' => 'GROUP DESCRIPTION FOR TX SHOW',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'Desc Fallback Item',
        'code' => 'AJD-DESC-FALLBACK-M',
        'description' => '',
    ]);
    seedParentCatalogFromGroup($group, $item);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-DESC-FALLBACK']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'price' => 214500,
        'total' => 214500,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('GROUP DESCRIPTION FOR TX SHOW', false);
});

it('print invoice respects view column query params', function () {
    $group = ItemGroup::factory()->create([
        'description' => 'PRINT DESCRIPTION COLUMN',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'RAW ITEM NAME',
        'code' => 'AJD-PRINT-COL-M',
        'description' => '',
    ]);
    seedParentCatalogFromGroup($group, $item);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-PRINT-COLS']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => '0',
            'barcode' => '0',
            'sku' => '1',
            'name' => '0',
            'desc' => '1',
        ]))
        ->assertOk()
        ->assertSee('AJD-PRINT-COL-M', false)
        ->assertSee('PRINT DESCRIPTION COLUMN', false)
        ->assertDontSee('RAW ITEM NAME', false)
        ->assertDontSee('>Img<', false)
        ->assertDontSee('>Barcode<', false);
});

it('transaction show page builds print invoice href from view checkboxes', function () {
    $transaction = Transaction::factory()->create(['invoice' => 'TX-PRINT-HREF']);

    $this->actingAs($this->user)
        ->get(route('transactions.show', $transaction))
        ->assertOk()
        ->assertSee('itemViewQuery()', false)
        ->assertSee('?v='.$transaction->updated_at?->timestamp.'&', false)
        ->assertSee("params.set('sort_col', this.sortCol)", false)
        ->assertSee('name="desc"', false)
        ->assertSee('x-model="showLegacyCode"', false);
});

it('renders the print page with item rows sorted by request params', function () {
    $low = Item::factory()->create(['name' => 'Low Qty Shirt', 'code' => 'LOW-QTY-PRINT']);
    $high = Item::factory()->create(['name' => 'High Qty Shirt', 'code' => 'HIGH-QTY-PRINT']);
    $transaction = Transaction::factory()->create(['invoice' => 'TX-PRINT-SORT']);

    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $low->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $high->id,
        'quantity' => 9,
        'price' => 10_000,
        'total' => 90_000,
    ]);

    $html = $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'sort_col' => 'qty',
            'sort_dir' => 'desc',
            'sku' => 1,
            'name' => 1,
        ]))
        ->assertOk()
        ->getContent();

    expect(strpos($html, 'High Qty Shirt'))->toBeLessThan(strpos($html, 'Low Qty Shirt'));
});

it('print invoice shows legacy code with code fallback in shared sku column', function () {
    $item = Item::factory()->create([
        'name' => 'Legacy Item',
        'code' => 'NEW-SKU-01',
        'legacy_code' => 'OLD-SKU-01',
    ]);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-LEGACY-PRINT']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => '0',
            'barcode' => '0',
            'sku' => '0',
            'legacy' => '1',
            'name' => '0',
        ]))
        ->assertOk()
        ->assertSee('Legacy code', false)
        ->assertSee('OLD-SKU-01', false)
        ->assertDontSee('NEW-SKU-01', false);
});

it('print invoice shows sku code only when legacy code is disabled', function () {
    $item = Item::factory()->create([
        'name' => 'Sku Item',
        'code' => 'NEW-SKU-02',
        'legacy_code' => 'OLD-SKU-02',
    ]);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-SKU-PRINT']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => '0',
            'barcode' => '0',
            'sku' => '1',
            'legacy' => '0',
            'name' => '0',
        ]))
        ->assertOk()
        ->assertSee('SKU', false)
        ->assertSee('NEW-SKU-02', false)
        ->assertDontSee('OLD-SKU-02', false);
});

it('print invoice hides shared sku column when sku and legacy code are disabled', function () {
    $item = Item::factory()->create([
        'name' => 'Hidden Sku Item',
        'code' => 'HIDDEN-SKU',
        'legacy_code' => 'HIDDEN-LEGACY',
    ]);

    $transaction = Transaction::factory()->create(['invoice' => 'TX-HIDE-SKU']);
    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 10_000,
        'total' => 10_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('transactions.print', [
            'transaction' => $transaction,
            'image' => '0',
            'barcode' => '0',
            'sku' => '0',
            'legacy' => '0',
            'name' => '1',
        ]))
        ->assertOk()
        ->assertDontSee('HIDDEN-SKU', false)
        ->assertDontSee('HIDDEN-LEGACY', false)
        ->assertDontSee('>SKU<', false)
        ->assertDontSee('Legacy code', false);
});
