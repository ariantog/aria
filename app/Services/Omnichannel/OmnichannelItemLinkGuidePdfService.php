<?php

namespace App\Services\Omnichannel;

use App\Services\Shopee\ShopeeItemAutoLinkService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class OmnichannelItemLinkGuidePdfService
{
    public function download(): Response
    {
        $maxAttempts = ShopeeItemAutoLinkService::MAX_ATTEMPTS;

        return Pdf::loadView('omnichannel.pdf.item-link-panduan', [
            'maxAttempts' => $maxAttempts,
            'generatedAt' => now()->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i'),
        ])
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
            ])
            ->download('aria-panduan-item-link-marketplace.pdf');
    }
}