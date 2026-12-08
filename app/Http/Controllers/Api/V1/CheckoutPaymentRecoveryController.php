<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CheckoutPaymentRecoveryService;
use App\Support\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutPaymentRecoveryController extends Controller
{
    public function __construct(
        private readonly CheckoutPaymentRecoveryService $recoveryService
    ) {
    }

    public function recoverable(Request $request): JsonResponse
    {
        return $this->recoveryService->recoverable($request);
    }

    public function status(Request $request, int $order): JsonResponse
    {
        return $this->withConflictState($this->recoveryService->status($request, $order));
    }

    public function prepareRetry(Request $request, int $order): JsonResponse
    {
        return $this->recoveryService->prepareRetry($request, $order);
    }

    public function switchToCod(Request $request, int $order): JsonResponse
    {
        return $this->recoveryService->switchToCod($request, $order);
    }

    public function cancel(Request $request, int $order): JsonResponse
    {
        return $this->withConflictState($this->recoveryService->cancel($request, $order));
    }

    private function withConflictState(JsonResponse $response): JsonResponse
    {
        if ($response->getStatusCode() !== 409) {
            return $response;
        }

        $content = $response->getData(true);
        $pending = ($content['state'] ?? null) === 'unknown' && isset($content['reason']);
        $code = $pending ? 'payment_cancellation_pending' : 'payment_status_unavailable';
        $message = $pending ? __('checkout_recovery.cancellation_pending') : __('checkout_recovery.payment_unverified');
        return $response->setData([
            'identical_code' => ApiEnvelope::configForStatus(409)['identical_code'],
            'message' => $message,
            'content' => $content,
            'errors' => ApiEnvelope::singleError($code, $message),
        ]);
    }
}
