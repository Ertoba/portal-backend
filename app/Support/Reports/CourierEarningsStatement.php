<?php

namespace App\Support\Reports;

use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

final class CourierEarningsStatement
{
    public const LOGO = 'assets/brand/mili-courier-report.png';

    public static function text(string $key): string
    {
        return __('courier_earnings.'.$key, [], 'ka');
    }

    public static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        try {
            return Carbon::parse($value)->format('d.m.Y');
        } catch (\Exception) {
            return '—';
        }
    }

    public static function paymentLabel(?string $method): string
    {
        return match (strtolower(trim($method ?? ''))) {
            '' => '—',
            'cash', 'cash_payment', 'cash_on_delivery', 'cash_after_service' => self::text('cash'),
            'wallet' => self::text('wallet'),
            'keepz', 'keepz_payment' => self::text('keepz'),
            'digital_payment', 'pay_now' => self::text('digital'),
            'offline_payment' => self::text('offline'),
            'partial_payment' => self::text('partial'),
            'bog', 'bog_payment', 'bank_of_georgia' => self::text('bog'),
            'tbc', 'tbc_payment' => self::text('tbc'),
            default => self::text('other_payment'),
        };
    }

    public static function render(View $view): string
    {
        $directories = (new ConfigVariables())->getDefaults()['fontDir'];
        $fonts = (new FontVariables())->getDefaults()['fontdata'];
        $pdf = new Mpdf([
            'tempDir' => storage_path('tmp'),
            'mode' => 'utf-8',
            'format' => [190, 250],
            'fontDir' => [...$directories, public_path('assets/fonts')],
            'fontdata' => $fonts + [
                'miligeorgian' => [
                    'R' => 'NotoSansGeorgian-Regular.ttf',
                    'B' => 'NotoSansGeorgian-Bold.ttf',
                ],
            ],
            'default_font' => 'miligeorgian',
        ]);

        $pdf->WriteHTML($view->render());

        return $pdf->Output('', Destination::STRING_RETURN);
    }
}
