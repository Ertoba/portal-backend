<?php

namespace App\Http\Controllers\Api\V1;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Http\Controllers\KeepzPaymentController;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Services\CheckoutReservationService;
use App\Support\Payment\KeepzWebUrls;
use App\Support\Payment\KeepzAttemptState;
use App\Support\Payment\WebCheckoutAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CheckoutPaymentIntentController extends Controller
{
    public function __construct(private readonly CheckoutReservationService $reservations) {}

    public function store(Request $request, int $order): JsonResponse
    {
        $owned = Order::withoutGlobalScopes()->find($order);
        if (!$owned || !WebCheckoutAccess::owns($request, $owned)) {
            return response()->json(['errors' => [['code' => 'checkout_access_required', 'message' => 'Checkout access could not be verified.']]], 404);
        }
        $returnUrl = KeepzWebUrls::returnUrl($request->input('return_url'), $order);
        if ($returnUrl === null) {
            return response()->json(['errors' => [['code' => 'invalid_return_url', 'message' => 'Invalid checkout return address.']]], 422);
        }
        $payment = DB::transaction(function () use ($request, $order, $returnUrl): PaymentRequest|JsonResponse {
            $locked = Order::withoutGlobalScopes()->whereKey($order)->lockForUpdate()->firstOrFail();
            if (!WebCheckoutAccess::owns($request, $locked)) {
                return response()->json(['state' => 'blocked'], 404);
            }
            $attempts = PaymentRequest::query()->whereIn('attribute', ['order', 'order_place'])
                ->where('attribute_id', $order)->lockForUpdate()->get();
            if ($attempts->contains(fn ($attempt) => KeepzAttemptState::reviewRequired($attempt))) {
                return response()->json(['order_id' => $order, 'state' => 'review'], 409);
            }
            if (!WebCheckoutAccess::owns($request, $locked) || !$this->reservations->allowsPaymentCreation($locked)) {
                return response()->json(['order_id' => $order, 'state' => $locked->payment_status === 'paid' ? 'paid' : 'blocked', 'order_status' => $locked->order_status, 'payment_status' => $locked->payment_status], 409);
            }
            if (!in_array($locked->payment_method, ['digital_payment', 'keepz', 'partial_payment'], true)
                || !in_array($locked->payment_status, ['unpaid', 'partially_paid'], true)) {
                return response()->json(['errors' => [['code' => 'unsupported_payment_state', 'message' => 'This payment cannot be started here.']]], 409);
            }
            $amount = round((float) $locked->order_amount - (float) $locked->partially_paid_amount, 2);
            if ($amount <= 0) {
                return response()->json(['errors' => [['code' => 'invalid_amount', 'message' => 'Invalid order amount.']]], 422);
            }
            $this->reservations->register($locked);
            if ($attempts->contains(fn ($attempt) => (bool) $attempt->is_paid)) {
                return response()->json(['order_id' => $order,
                    'state' => $locked->payment_status === 'paid' ? 'paid' : 'review',
                    'payment_status' => $locked->payment_status], 409);
            }
            if ($attempts->contains(fn ($attempt) => $attempt->payment_method !== 'keepz')) {
                return response()->json(['errors' => [['code' => 'payment_status_unavailable', 'message' => 'The existing payment requires verification.']]], 409);
            }
            $active = $attempts->filter(fn ($attempt) => !KeepzAttemptState::closedForReplacement($attempt));
            if ($active->count() > 1) {
                Log::warning('Keepz checkout needs reconciliation', ['order_id' => $order, 'reason' => 'multiple_active_attempts']);
                return response()->json(['errors' => [['code' => 'payment_status_unavailable', 'message' => 'The existing payment requires verification.']]], 409);
            }
            $payment = $active->first();
            if (!$payment) {
                $payment = new PaymentRequest();
                $payment->payment_amount = $amount;
                $payment->success_hook = 'order_place';
                $payment->failure_hook = 'order_failed';
                $payment->payer_id = $locked->user_id;
                $payment->receiver_id = '100';
                $payment->currency_code = strtoupper((string) (Helpers::get_business_settings('currency', false) ?: 'GEL'));
                $payment->payment_method = 'keepz';
                $payment->additional_data = json_encode(['business_name' => Helpers::get_business_settings('business_name', false),
                    'keepz_web_checkout' => true, 'keepz_intent_prepared_at' => now()->toIso8601String()]);
                $payment->payer_information = json_encode(['name' => 'Customer', 'email' => '', 'phone' => '']);
                $payment->receiver_information = json_encode(['name' => 'MILI', 'image' => '']);
                $payment->attribute = 'order';
                $payment->attribute_id = $order;
                $payment->payment_platform = 'web';
            }
            $payment->external_redirect_link = $returnUrl;
            $payment->saveOrFail();
            return $payment;
        }, 1);
        if ($payment instanceof JsonResponse) {
            return $payment;
        }
        // Persist the attempt UUID BEFORE contacting the provider. If the
        // response is lost, reconciliation still has its durable identity.
        try {
            $intentRequest = Request::create('/', 'GET', ['payment_platform' => 'web', 'keepz_flow' => 'hosted']);
            $response = app(KeepzPaymentController::class)->mobileIntentById((string) $payment->id, $intentRequest);
            $payload = $response->getData(true);
            if ($response->getStatusCode() === 422 && ($payload['state'] ?? null) === 'not_started'
                && ($payload['reason'] ?? null) === 'split_unavailable') {
                return response()->json(['order_id' => $order] + $payload, 422)
                    ->header('Cache-Control', 'no-store, private');
            }
            $url = $payload['url'] ?? null;
            if ($response->getStatusCode() !== 200 || !is_string($url) || !KeepzWebUrls::checkout($url)) {
                return response()->json(['order_id' => $order, 'state' => 'unknown', 'errors' => [['code' => 'payment_status_unavailable', 'message' => 'Payment could not be started safely. Please check its status.']]], 409);
            }
            return response()->json($payload + [
                'order_id' => $order, 'amount' => (float) $payment->payment_amount, 'currency' => $payment->currency_code,
                'attempt_id' => (string) $payment->id, 'checkout_url' => $url,
                'allowed_checkout_hosts' => KeepzWebUrls::checkoutHosts(),
            ])->header('Cache-Control', 'no-store, private');
        } catch (\Throwable $exception) {
            Log::warning('Keepz web intent needs reconciliation', ['order_id' => $order, 'payment_id' => (string) $payment->id, 'exception_type' => get_class($exception)]);
            return response()->json(['order_id' => $order, 'state' => 'unknown', 'errors' => [['code' => 'payment_status_unavailable', 'message' => 'Payment status could not be verified.']]], 409);
        }
    }
}
