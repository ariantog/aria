<?php

namespace App\Services\Omnichannel;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class OmnichannelOrderErrorsGuidePdfService
{
    public function download(): Response
    {
        return Pdf::loadView('omnichannel.pdf.order-errors-panduan', [
            'generatedAt' => now()->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i'),
        ])
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
            ])
            ->download('aria-panduan-error-native-post-omnichannel.pdf');
    }
}