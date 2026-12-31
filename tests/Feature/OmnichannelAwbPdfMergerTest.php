<?php

use App\Services\Marketplace\OmnichannelAwbPdfMerger;
use App\Services\Marketplace\Support\OmnichannelAwbUnduhException;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use Smalot\PdfParser\Parser;

function mergerTestPdf(string ...$pages): string
{
    $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
    foreach ($pages as $label) {
        $pdf->AddPage('P', [105, 148]);
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(80, 8, $label);
    }

    return $pdf->Output('S');
}

function mergerTestFixture(string $name): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/awb/'.$name));
}

function mergerTestLabel(string $orderRef, string $pdf, string $channel = 'shopee'): array
{
    return ['storage_channel' => $channel, 'order_ref' => $orderRef, 'pdf' => $pdf];
}

/**
 * @return list<string>
 */
function mergerTestPageTexts(string $pdf): array
{
    return array_map(
        static fn ($page) => trim($page->getText()),
        (new Parser)->parseContent($pdf)->getPages(),
    );
}

it('merges stored awb pdfs into one multipage pdf in the given order', function () {
    $result = app(OmnichannelAwbPdfMerger::class)->merge([
        mergerTestLabel('B', mergerTestPdf('PAGE-B')),
        mergerTestLabel('A', mergerTestPdf('PAGE-A1', 'PAGE-A2')),
    ]);

    expect(mergerTestPageTexts($result['merged']))->toBe(['PAGE-B', 'PAGE-A1', 'PAGE-A2'])
        ->and($result['separate'])->toBe([]);
});

it('merges labels that use compressed cross-reference and object streams', function () {
    $result = app(OmnichannelAwbPdfMerger::class)->merge([
        mergerTestLabel('SHP', mergerTestPdf('PAGE-SHP')),
        mergerTestLabel('TT', mergerTestFixture('compressed-xref.pdf'), 'tiktok'),
    ]);

    expect(mergerTestPageTexts($result['merged']))->toBe(['PAGE-SHP', 'TT-SAMPLE'])
        ->and($result['separate'])->toBe([]);
});

it('adds a batch pdf stored under several orders only once', function () {
    $batch = mergerTestPdf('PAGE-1', 'PAGE-2', 'PAGE-3');

    $result = app(OmnichannelAwbPdfMerger::class)->merge([
        mergerTestLabel('1', $batch),
        mergerTestLabel('X', mergerTestPdf('PAGE-X')),
        mergerTestLabel('2', $batch),
        mergerTestLabel('3', $batch),
    ]);

    expect(mergerTestPageTexts($result['merged']))->toBe(['PAGE-1', 'PAGE-2', 'PAGE-3', 'PAGE-X']);
});

it('rejects one single-page label stored under several orders', function () {
    $copy = mergerTestPdf('WRONG');

    try {
        app(OmnichannelAwbPdfMerger::class)->merge([
            mergerTestLabel('GOOD', mergerTestPdf('PAGE-GOOD')),
            mergerTestLabel('DUP-1', $copy),
            mergerTestLabel('DUP-2', $copy),
        ]);
        $this->fail('Expected OmnichannelAwbUnduhException.');
    } catch (OmnichannelAwbUnduhException $e) {
        expect($e->getMessage())->toContain('DUP-1, DUP-2')->not->toContain('GOOD')
            ->and(array_column($e->rows, 'order_ref'))->toBe(['DUP-1', 'DUP-2']);
    }
});

it('returns unreadable labels separately and still merges the rest', function () {
    $result = app(OmnichannelAwbPdfMerger::class)->merge([
        mergerTestLabel('A', mergerTestPdf('PAGE-A')),
        mergerTestLabel('ENC', mergerTestFixture('encrypted.pdf')),
        mergerTestLabel('BROKEN', '%PDF-1.4 broken'),
        mergerTestLabel('B', mergerTestPdf('PAGE-B')),
    ]);

    expect(mergerTestPageTexts($result['merged']))->toBe(['PAGE-A', 'PAGE-B'])
        ->and(array_column($result['separate'], 'order_refs'))->toBe([['ENC'], ['BROKEN']]);
});
