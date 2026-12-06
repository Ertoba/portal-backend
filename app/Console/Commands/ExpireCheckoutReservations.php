<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\CheckoutReservationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpireCheckoutReservations extends Command
{
    protected $signature = 'checkout:expire-reservations {--limit= : Maximum orders to inspect}';

    protected $description = 'Reconcile expired unpaid checkout reservations before releasing inventory';

    public function handle(CheckoutReservationService $service): int
    {
        $limit = (int) ($this->option('limit') ?: config('checkout_reservations.batch_size', 10));
        $deadline = microtime(true) + max(30, (int) config('checkout_reservations.batch_seconds', 240));
        $processed = 0;
        foreach ($service->dueOrderIds($limit) as $orderId) {
            if (microtime(true) > $deadline) {
                break;
            }
            $order = Order::withoutGlobalScopes()->find($orderId);
            if (! $order) {
                continue;
            }
            try {
                $service->cancel($order, ['reason' => 'Unpaid checkout reservation expired'], true);
                $processed++;
            } catch (Throwable) {
                Log::critical('Checkout reservation sweep requires retry', ['order_id' => $orderId, 'reason' => 'sweep_failed']);
            }
        }
        $this->info('Checkout reservations inspected: '.$processed);

        return self::SUCCESS;
    }
}
