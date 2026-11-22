<?php

namespace App\Http\Controllers\Api\V1\Customer\Wallet;

use App\Http\Controllers\Api\BaseApiController;
use App\Services\Payment\WalletPaymentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentStatusController extends BaseApiController
{
    public function __construct(private readonly WalletPaymentStatusService $service)
    {
    }

    public function show(Request $request, string $paymentId): JsonResponse
    {
        if (! $request->user()) {
            return $this->responseFormatter(config('response.unauthorized_401'));
        }
        $status = $this->service->status($request->user()->id, $paymentId);

        return ($status
            ? $this->responseFormatter(config('response.default_200'), $status)
            : $this->responseFormatter(config('response.default_404'))
        )->header('Cache-Control', 'no-store, private');
    }
}
