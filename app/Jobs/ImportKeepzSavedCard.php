<?php

namespace App\Jobs;

use App\Http\Controllers\KeepzPaymentController;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ImportKeepzSavedCard implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;
    public array $backoff = [20, 90, 300];

    public function __construct(public readonly string $paymentId) {}

    public function handle(KeepzPaymentController $gateway): void
    {
        $gateway->importSavedCard($this->paymentId);
    }
}
