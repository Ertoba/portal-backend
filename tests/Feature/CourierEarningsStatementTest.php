<?php

namespace Tests\Feature;

use App\Support\Reports\CourierEarningsStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CourierEarningsStatementTest extends TestCase
{
    #[DataProvider('reports')]
    public function test_statement_renders_in_georgian_even_when_application_is_english(string $name, string $expected): void
    {
        app()->setLocale('en');
        config(['currency_symbol_position' => 'right', 'currency_symbol' => '₾', 'round_up_to_digit' => 2]);

        $statement = CourierEarningsStatement::class;
        $reportLogo = public_path($statement::LOGO);
        $view = view('invoice-pdf.'.$name, [
            'statement' => $statement,
            'reportLogo' => $reportLogo,
            'dm' => (object) ['full_name' => 'სატესტო კურიერი', 'phone' => '000000000', 'earning' => true],
            'earnings' => collect([(object) [
                'created_at' => '2026-12-13 09:12:01', 'original_delivery_charge' => 5,
                'dm_tips' => 2, 'order_id' => 10, 'order' => (object) ['payment_method' => 'keepz'],
                'transaction_id' => 'DEMO-1', 'point' => 7, 'converted_amount' => 3.5,
                'amount' => 4, 'refer_type' => 'referrerBonus',
            ]]),
            'businessData' => ['phone' => '', 'email_address' => ''],
            'startDate' => '2026-12-01',
            'endDate' => '2026-12-13',
        ]);

        $html = $view->render();
        $this->assertStringContainsString('შემოსავლების ამონაწერი', $html);
        $this->assertStringContainsString('ტელეფონის ნომერი', $html);
        $this->assertStringContainsString('01.12.2026', $html);
        $this->assertStringContainsString($expected, $html);
        $this->assertStringContainsString($reportLogo, $html);
        $this->assertStringNotContainsString('Earning statement', $html);
        $this->assertSame('en', app()->getLocale());

        $pdf = $statement::render($view);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/Subtype /Image', $pdf);
        if ($directory = getenv('COURIER_PDF_FIXTURES')) {
            file_put_contents($directory.'/'.$name.'.pdf', $pdf);
        }
    }

    public static function reports(): array
    {
        return [
            ['deliveryman-report-invoice', 'ქიფსი'],
            ['loyalty-earning-report-invoice', 'გადაცვლილი ქულები'],
            ['referral-earning-report-invoice', 'რეფერალური ბონუსი'],
        ];
    }
}
