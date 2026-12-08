<?php

namespace App\Services;

use App\Models\Transaction;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;

class TransactionInvoiceService
{
    public function __construct(
        protected InvoiceBrandingService $brandingService,
    ) {}

    public function invoiceCacheVersion(Transaction $transaction): int
    {
        return (int) ($transaction->updated_at?->timestamp
            ?? $transaction->created_at?->timestamp
            ?? time());
    }

    public function invoiceFileName(Transaction $transaction): string
    {
        return 'invoice_'.$transaction->id.'_'.$this->invoiceCacheVersion($transaction).'.pdf';
    }

    public function invoiceDiskPath(string $fileName): string
    {
        $path = rtrim((string) config('core-nation.invoice_path'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! File::isDirectory($path)) {
            File::makeDirectory($path, 0755, true);
        }

        return $path.$fileName;
    }

    public function invoiceDirectory(): string
    {
        $path = rtrim((string) config('core-nation.invoice_path'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! File::isDirectory($path)) {
            File::makeDirectory($path, 0755, true);
        }

        return $path;
    }

    public function invoicePublicUrl(string $fileName): string
    {
        return rtrim((string) config('core-nation.invoice_url'), '/').'/'.$fileName;
    }

    public function resolveInvoicePdfPath(Transaction $transaction): ?string
    {
        $expected = $this->invoiceDiskPath($this->invoiceFileName($transaction));
        if (File::exists($expected)) {
            return $expected;
        }

        return null;
    }

    public function invoicePdfUrl(Transaction $transaction): ?string
    {
        if (! $this->invoicePdfExists($transaction)) {
            return null;
        }

        return route('transactions.pdf.show', $transaction).'?v='.$this->invoiceCacheVersion($transaction);
    }

    public function invoicePdfExists(Transaction $transaction): bool
    {
        return $this->resolveInvoicePdfPath($transaction) !== null;
    }

    public function deleteInvoicePdf(Transaction $transaction): void
    {
        $this->deleteInvoicePdfs($transaction);
    }

    public function deleteInvoicePdfs(Transaction $transaction): void
    {
        $pattern = $this->invoiceDirectory().'invoice_'.$transaction->id.'*.pdf';

        foreach (glob($pattern) ?: [] as $file) {
            if (File::isFile($file)) {
                File::delete($file);
            }
        }
    }

    public function ensureInvoicePdf(Transaction $transaction): string
    {
        return $this->createInvoicePdf($transaction, regenerate: false);
    }

    public function createInvoicePdf(Transaction $transaction, bool $regenerate = true, ?array $itemView = null): string
    {
        $transaction->refresh();

        $fileName = $this->invoiceFileName($transaction);
        $filePath = $this->invoiceDiskPath($fileName);

        if (File::exists($filePath) && ! $regenerate) {
            return $this->invoicePublicUrl($fileName);
        }

        $transaction->loadMissing(['details.item.group', 'sender', 'receiver', 'user']);

        if ($regenerate) {
            $this->deleteInvoicePdfs($transaction);
        } elseif (File::exists($filePath)) {
            File::delete($filePath);
        }

        $typeLabel = $transaction->getTypeLabel();
        $branding = $this->brandingService->forTransaction($transaction);
        $itemView ??= \App\Support\TransactionItemViewOptions::defaults();

        Pdf::loadView('transactions.pdf.invoice', compact('transaction', 'typeLabel', 'branding', 'itemView'))
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'isPhpEnabled' => true,
            ])
            ->save($filePath);

        return $this->invoicePublicUrl($fileName);
    }

    public function receiptFileName(Transaction $transaction): string
    {
        return 'receipt_'.$transaction->id.'_'.$this->invoiceCacheVersion($transaction).'.pdf';
    }

    public function resolveReceiptPdfPath(Transaction $transaction): ?string
    {
        $expected = $this->invoiceDiskPath($this->receiptFileName($transaction));
        if (File::exists($expected)) {
            return $expected;
        }

        return null;
    }

    public function receiptPdfExists(Transaction $transaction): bool
    {
        return $this->resolveReceiptPdfPath($transaction) !== null;
    }

    public function deleteReceiptPdfs(Transaction $transaction): void
    {
        $pattern = $this->invoiceDirectory().'receipt_'.$transaction->id.'*.pdf';

        foreach (glob($pattern) ?: [] as $file) {
            if (File::isFile($file)) {
                File::delete($file);
            }
        }
    }

    public function createReceiptPdf(Transaction $transaction, bool $regenerate = true): string
    {
        $transaction->refresh();

        $fileName = $this->receiptFileName($transaction);
        $filePath = $this->invoiceDiskPath($fileName);

        if (File::exists($filePath) && ! $regenerate) {
            return $this->invoicePublicUrl($fileName);
        }

        $transaction->loadMissing(['details.item.group', 'sender', 'receiver', 'user']);
        $branding = $this->brandingService->forTransaction($transaction);

        if ($regenerate) {
            $this->deleteReceiptPdfs($transaction);
        } elseif (File::exists($filePath)) {
            File::delete($filePath);
        }

        $widthPt = 58 / 25.4 * 72;

        Pdf::loadView('transactions.pdf.receipt', compact('transaction', 'branding'))
            ->setPaper([0, 0, $widthPt, 2000], 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'isPhpEnabled' => true,
            ])
            ->save($filePath);

        return $this->invoicePublicUrl($fileName);
    }

    /**
     * @return array<string, string>
     */
    public function noStoreResponseHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ];
    }
}