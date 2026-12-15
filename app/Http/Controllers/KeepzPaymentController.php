<?php

namespace App\Http\Controllers;

use App\Models\BusinessSetting;
use App\Models\DisbursementWithdrawalMethod;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Support\Payment\KeepzFailureFinalizer;
use App\Support\Payment\KeepzHostedDeclineTrial;
use App\Support\Payment\KeepzStatusIdentity;
use App\Support\Payment\KeepzVerifiedFailure;
use App\Support\Payment\KeepzCashCollectionSettlement;
use App\Support\Payment\KeepzWalletSettlement;
use App\Traits\Processor;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use App\Services\CheckoutReservationService;
use App\Services\KeepzSavedCards;
use App\Support\Payment\KeepzOrderSettlement;
use App\Support\Payment\KeepzMoney;
use App\Support\Payment\KeepzAttemptState;
use App\Support\Payment\KeepzSplitUnavailable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use Throwable;

class KeepzPaymentController extends Controller
{
    use Processor;

    private const TEST_API_BASE_URL = 'https://gateway.dev.keepz.me/ecommerce-service';
    private const LIVE_API_BASE_URL = 'https://gateway.keepz.me/ecommerce-service';
    private const SUPPORTED_CURRENCIES = ['GEL', 'USD', 'EUR'];
    private const DIRECT_LINK_PROVIDERS = ['DEFAULT', 'BOG', 'TBC', 'CREDO'];
    private const OPEN_BANKING_PROVIDERS = ['TBC', 'BOG', 'CREDO', 'LB'];
    private const CRYPTO_PROVIDERS = ['CITYPAY'];
    private const INSTALLMENT_PROVIDERS = ['CREDO'];

    private mixed $config_values;
    private PaymentRequest $payment;
    private bool $isLiveMode = false;

    public function __construct(PaymentRequest $payment)
    {
        $config = $this->payment_config('keepz', 'payment_config');

        if (!is_null($config) && $config->mode == 'live') {
            $this->isLiveMode = true;
            $this->config_values = json_decode($config->live_values);
        } else {
            $this->config_values = !is_null($config) ? json_decode($config->test_values) : null;
        }

        $this->payment = $payment;
    }

    public function payment(Request $request)
    {
        return $this->withCreationLock($request->input('payment_id'), fn () => $this->hostedPayment($request));
    }

    /** Durable creation lease: no provider request runs inside an SQL retry. */
    private function withCreationLock(mixed $paymentId, callable $create, ?array $authorizedCardChoice = null)
    {
        if (! is_string($paymentId) || ! Str::isUuid($paymentId)) {
            return $create(); // Preserve the existing input validation response.
        }

        $nonce = (string) Str::uuid();
        $started = false;
        $firstCreation = false;
        $cardOptions = [];
        $claim = DB::transaction(function () use ($paymentId, $nonce, $authorizedCardChoice, &$started, &$firstCreation, &$cardOptions) {
            $candidate = PaymentRequest::query()->whereKey($paymentId)->first();
            $order = $candidate && KeepzOrderSettlement::handles($candidate)
                ? Order::withoutGlobalScopes()->whereKey($candidate->attribute_id)->lockForUpdate()->first() : null;
            if ($candidate && KeepzOrderSettlement::handles($candidate)
                && (!$order || !app(CheckoutReservationService::class)->allowsPaymentCreation($order))) {
                return response()->json(['state' => $order?->payment_status === 'paid' ? 'paid' : 'blocked', 'message' => 'This order cannot start another payment.'], 409);
            }
            $locked = PaymentRequest::query()->whereKey($paymentId)->lockForUpdate()->first();
            if ($locked && KeepzAttemptState::reviewRequired($locked)) {
                return response()->json(['state' => 'review'], 409);
            }
            if (!$locked || (bool) $locked->is_paid) {
                return response()->json(['state' => $locked?->is_paid ? 'paid' : 'blocked'], 409);
            }
            $metadata = $this->getPaymentMetadata($locked);
            $choice = $metadata['keepz_card_choice'] ?? null;
            if ($choice !== $authorizedCardChoice) {
                return response()->json(['message' => 'This card option is unavailable.'], 403);
            }
            if ($choice !== null) {
                $cardOwner = $authorizedCardChoice['owner'];
                $scope = $this->savedCardScope();
                if (!$cardOwner || (int) $locked->payer_id !== $cardOwner || ($choice['owner'] ?? null) !== $cardOwner
                    || !$order || (bool) $order->is_guest || (int) $order->user_id !== $cardOwner
                    || $scope === null || ($choice['scope'] ?? null) !== $scope) {
                    return response()->json(['message' => 'This card option is unavailable.'], 403);
                }
                if (!KeepzMoney::same(round((float) $order->order_amount - (float) $order->partially_paid_amount, 2), $locked->payment_amount)) {
                    return response()->json(['state' => 'unknown', 'message' => 'The payment total changed.'], 409);
                }
                if (!empty($choice['save'])) {
                    $cardOptions = ['saveCard' => true, 'directLinkProvider' => 'CREDO'];
                } elseif ($this->cachedCheckoutUrl($locked) === null) {
                    $card = app(KeepzSavedCards::class)->active($cardOwner, $scope)->find($choice['id'] ?? null);
                    if (!$card) {
                        return response()->json(['message' => 'This saved card is unavailable.'], 422);
                    }
                    $cardOptions = ['cardToken' => $card->token];
                }
            }
            if (!empty($metadata['keepz_failure_handled']) || !empty($metadata['keepz_creation_rejected'])) {
                return response()->json(['message' => 'This payment session is no longer active.'], 409);
            }
            if (!empty($metadata['keepz_creation_inflight']) || !empty($metadata['keepz_creation_unknown'])) {
                return response()->json(['state' => 'unknown', 'message' => 'The existing payment requires verification.'], 409);
            }
            if ($this->cachedCheckoutUrl($locked) !== null) {
                return null;
            }
            $firstCreation = !empty($metadata['keepz_intent_prepared_at'])
                && empty($metadata['keepz_creation_started_at']) && empty($metadata['keepz_creation_nonce']);
            $metadata['keepz_creation_inflight'] = true;
            $metadata['keepz_creation_started_at'] = now()->toIso8601String();
            $metadata['keepz_creation_nonce'] = $nonce;
            $this->updatePaymentMetadata($locked, $metadata);
            $started = true;
            return null;
        }, 1);
        if ($claim !== null) {
            return $claim;
        }
        $splitRejected = false;
        try {
            $response = $create($cardOptions);
        } catch (KeepzSplitUnavailable $exception) {
            $splitRejected = true;
            $response = response()->json(['state' => 'unknown'], 409);
        } catch (Throwable $exception) {
            Log::warning('Keepz creation requires reconciliation', ['payment_id' => $paymentId, 'exception_type' => get_class($exception)]);
            $response = response()->json(['state' => 'unknown', 'message' => 'Payment status could not be verified.'], 503);
        }
        return DB::transaction(function () use ($paymentId, $nonce, $started, $firstCreation, $splitRejected, $response) {
            $candidate = PaymentRequest::query()->whereKey($paymentId)->first();
            $order = $candidate && KeepzOrderSettlement::handles($candidate)
                ? Order::withoutGlobalScopes()->whereKey($candidate->attribute_id)->lockForUpdate()->first() : null;
            $locked = PaymentRequest::query()->whereKey($paymentId)->lockForUpdate()->first();
            if (!$locked) {
                return response()->json(['state' => 'unknown'], 409);
            }
            $metadata = $this->getPaymentMetadata($locked);
            $interrupted = $started && !empty($metadata['keepz_creation_interrupted_at']);
            if ($started && !$interrupted && ($metadata['keepz_creation_nonce'] ?? null) === $nonce) {
                // A response code, timeout or a missing provider order is never
                // evidence that this UUID was rejected before dispatch.
                $rejected = $splitRejected && $firstCreation && !empty($metadata['keepz_creation_inflight'])
                    && KeepzAttemptState::withoutProviderEvidence($locked);
                $metadata['keepz_creation_inflight'] = false;
                $metadata['keepz_creation_unknown'] = !$rejected && empty($metadata['keepz_order_url_received'])
                    && !KeepzAttemptState::verifiedTerminal($locked) && !(bool) $locked->is_paid;
                if ($rejected) {
                    $metadata['keepz_creation_rejected'] = 'split_unavailable';
                    $response = response()->json([
                        'state' => 'not_started', 'reason' => 'split_unavailable',
                        'message' => 'Online payment is unavailable for this store.',
                    ], 422)->header('Cache-Control', 'no-store, private');
                }
                $this->updatePaymentMetadata($locked, $metadata);
            }
            if ((bool) $locked->is_paid) {
                return response()->json(['state' => KeepzAttemptState::reviewRequired($locked) ? 'review' : 'paid',
                    'payment_status' => $order?->payment_status ?? 'paid'], 409);
            }
            if ($order && !app(CheckoutReservationService::class)->allowsPaymentCreation($order)) {
                return response()->json(['state' => 'blocked', 'message' => 'This checkout requires reconciliation.'], 409);
            }
            if ($interrupted) {
                return response()->json(['state' => 'unknown', 'message' => 'The existing payment requires verification.'], 409);
            }
            return $response;
        }, 1);
    }

    private function cachedCheckoutUrl(PaymentRequest $payment): ?string
    {
        try {
            $encrypted = $this->getPaymentMetadata($payment)['keepz_checkout_url_encrypted'] ?? null;
            $url = is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
            return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function hostedPayment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $payment = $this->payment::where(['id' => $request['payment_id']])->where(['is_paid' => 0])->first();

        if (!isset($payment) || !$this->isConfigured() || !$this->isCurrencySupported($payment)) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        $cached = $this->cachedCheckoutUrl($payment);
        $response = $cached !== null ? ['urlForQR' => $cached]
            : $this->createKeepzOrder($payment, $this->buildCreateOrderPayload($payment));
        $redirectUrl = $this->redirectUrlFromResponse($response);

        if ($redirectUrl !== null) {
            $metadata = $this->getPaymentMetadata($payment);
            $metadata['keepz_order_created_at'] = now()->toIso8601String();
            $metadata['keepz_order_url_received'] = true;
            $metadata['keepz_checkout_url_encrypted'] = Crypt::encryptString($redirectUrl);
            $metadata['keepz_create_response'] = $this->safeGatewayPayload($response);
            $this->updatePaymentMetadata($payment, $metadata);

            return response()
                ->view('payment-views.keepz-redirect', [
                    'payment' => $payment,
                    'redirectUrl' => $redirectUrl,
                    'amount' => number_format((float) $payment->payment_amount, 2),
                    'currency' => strtoupper($payment->currency_code ?? 'GEL'),
                    'title' => $this->checkoutTitle($payment),
                    'isLiveMode' => $this->isLiveMode,
                ])
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        $this->logGatewayResponse('Keepz order was not created', $payment, $response);

        // A network timeout, malformed create response or missing checkout URL
        // is NOT proof that Keepz declined the payment. The provider may already
        // have created the order: canceling our order here would race a later
        // SUCCESS callback and can cause a false failure/COD fallback.
        // Only a clearly terminal provider response may invoke the failure hook.
        if (KeepzVerifiedFailure::matches($response)) {
            $failedPayment = $this->finalizeFailedPayment(
                $payment,
                null,
                data_get($response, 'status') ?? data_get($response, 'orderStatus')
            );

            if ($failedPayment) {
                $this->callFailureHook($failedPayment);
            }

            return $this->payment_response($failedPayment ?? $payment, 'fail');
        }

        Log::warning('Keepz order creation unresolved; payment left pending for reconciliation', [
            'payment_request_id' => $payment->id,
            'provider_status' => data_get($response, 'status'),
            'provider_status_code' => data_get($response, 'statusCode'),
        ]);

        return $this->payment_response($payment, 'fail');
    }

    public function mobileIntentById(string $paymentId, Request $request, ?array $authorizedCardChoice = null)
    {
        return $this->withCreationLock($paymentId, fn (array $options = []) => $this->mobileIntent($paymentId, $request, $options), $authorizedCardChoice);
    }

    private function mobileIntent(string $paymentId, Request $request, array $cardOptions = [])
    {
        $request->merge(['payment_id' => $paymentId]);

        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
            'keepz_flow' => 'required|string|in:hosted,open_banking,card,crypto,installment',
            'keepz_provider' => 'nullable|string|max:32',
            'personal_number' => 'nullable|string|max:32',
            'is_foreign' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $payment = $this->payment::where(['id' => $paymentId])->where(['is_paid' => 0])->first();

        if (!isset($payment) || !$this->isConfigured() || !$this->isCurrencySupported($payment)) {
            return response()->json([
                'message' => 'Keepz payment is not available for this order',
            ], 422);
        }

        $flow = $cardOptions !== [] ? 'card' : (string) $request->input('keepz_flow');
        $cached = $this->cachedCheckoutUrl($payment);
        if ($cached !== null) {
            $metadata = $this->getPaymentMetadata($payment);
            return response()->json([
                'payment_id' => $payment->id, 'url' => $cached, 'fallback_url' => $cached,
                'flow' => $metadata['keepz_mobile_flow'] ?? 'hosted',
                'provider' => $metadata['keepz_mobile_provider'] ?? null,
                'hosted_fallback' => (bool) ($metadata['keepz_mobile_hosted_fallback'] ?? true),
                'action' => $this->mobileIntentAction($metadata['keepz_mobile_flow'] ?? 'hosted', (bool) ($metadata['keepz_mobile_hosted_fallback'] ?? true)),
            ])->header('Cache-Control', 'no-store, private');
        }
        $directOptions = $cardOptions ?: $this->directOptionsFromRequest($request);

        if ($directOptions === null) {
            return response()->json([
                'message' => 'Unsupported Keepz payment provider',
            ], 422);
        }

        // Validate the split once. A hosted fallback after a direct request
        // must never be classified as an unsent attempt.
        $payload = $this->buildCreateOrderPayload($payment, $directOptions === []);
        $response = $this->createKeepzOrder($payment, $payload + $directOptions);
        $redirectUrl = $this->redirectUrlFromResponse($response);
        $usedHostedFallback = false;

        if ($redirectUrl === null && !empty($directOptions) && $flow !== 'card') {
            Log::warning('Keepz direct mobile intent failed, trying hosted fallback', [
                'payment_request_id' => $payment->id,
                'keepz_flow' => $flow,
                'keepz_provider' => $request->input('keepz_provider'),
                'status' => data_get($response, 'status'),
                'status_code' => data_get($response, 'statusCode'),
                'message' => data_get($response, 'message'),
            ]);

            $response = $this->createKeepzOrder($payment, $payload);
            $redirectUrl = $this->redirectUrlFromResponse($response);
            $usedHostedFallback = $redirectUrl !== null;
        }

        if ($redirectUrl === null) {
            if (isset($cardOptions['cardToken'])) {
                // A stored-credential attempt can complete without a browser URL.
                // The verified status, not the create response, decides settlement.
                $verified = $this->getOrderStatusPayload($payment);
                if ($verified !== null) {
                    $this->processKeepzStatus($payment, $verified);
                }

                return response()->json(['state' => 'pending'], 202)
                    ->header('Cache-Control', 'no-store, private');
            }
            $this->logGatewayResponse('Keepz mobile intent was not created', $payment, $response);

            return response()->json([
                'message' => 'Keepz payment could not be initialized',
            ], 422);
        }

        $metadata = $this->getPaymentMetadata($payment);
        $metadata['keepz_order_created_at'] = now()->toIso8601String();
        $metadata['keepz_order_url_received'] = true;
        $metadata['keepz_checkout_url_encrypted'] = Crypt::encryptString($redirectUrl);
        $metadata['keepz_mobile_flow'] = $flow;
        $metadata['keepz_mobile_provider'] = $request->input('keepz_provider');
        $metadata['keepz_mobile_hosted_fallback'] = $usedHostedFallback;
        $metadata['keepz_create_response'] = $this->safeGatewayPayload($response);
        $this->updatePaymentMetadata($payment, $metadata);

        return response()->json([
            'payment_id' => $payment->id,
            'url' => $redirectUrl,
            'fallback_url' => $redirectUrl,
            'flow' => $flow,
            'provider' => $request->input('keepz_provider'),
            'hosted_fallback' => $usedHostedFallback,
            'action' => $this->mobileIntentAction($flow, $usedHostedFallback),
        ]);
    }

    public function success(Request $request)
    {
        $payment = $this->resolvePaymentFromRequest($request);

        if (!$payment) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if ($payment->is_paid) {
            return $this->payment_response($payment, 'success');
        }

        $statusPayload = $this->getOrderStatusPayload($payment);

        if ($statusPayload) {
            $status = $this->processKeepzStatus($payment, $statusPayload);
            $payment = $this->payment::where(['id' => $payment->id])->first() ?? $payment;

            if ($status === 'success' || $payment->is_paid) {
                return $this->payment_response($payment, 'success');
            }

            if ($this->isFailureStatus($status)) {
                return $this->payment_response($payment, 'fail');
            }
        }

        return $this->payment_response($payment, 'fail');
    }

    public function fail(Request $request)
    {
        $payment = $this->resolvePaymentFromRequest($request);

        if (!$payment) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }

        if ($payment->is_paid) {
            return $this->payment_response($payment, 'success');
        }

        $statusPayload = $this->getOrderStatusPayload($payment);

        if ($statusPayload) {
            $status = $this->processKeepzStatus($payment, $statusPayload);
            $payment = $this->payment::where(['id' => $payment->id])->first() ?? $payment;

            if ($status === 'success' || $payment->is_paid) {
                return $this->payment_response($payment, 'success');
            }
        } else {
            // A browser 'fail' redirect is not a provider-verified terminal
            // state. If status lookup is down or mismatched, keep the original
            // payment pending so a delayed verified SUCCESS can reconcile.
            Log::warning('Keepz fail redirect had no verified provider status; left pending', [
                'payment_request_id' => $payment->id,
            ]);
        }

        return $this->payment_response($payment, 'fail');
    }

    public function callback(Request $request)
    {
        $payload = $this->extractBodyPayload($request);
        $payment = $this->resolvePaymentFromRequest($request, $payload);

        if (!$payment) {
            Log::warning('Keepz callback payment request was not found', [
                'integrator_order_id' => data_get($payload, 'integratorOrderId'),
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'not_found'], 404);
        }

        $statusPayload = $this->getOrderStatusPayload($payment);

        if (!$statusPayload) {
            Log::warning('Keepz callback status verification failed', [
                'payment_request_id' => $payment->id,
                'callback_status' => data_get($payload, 'status'),
            ]);

            return response()->json(['status' => 'status_unavailable'], 503);
        }

        $status = $this->processKeepzStatus($payment, $statusPayload);

        return response()->json([
            'status' => 'ok',
            'payment_status' => $status,
        ]);
    }

    private function isConfigured(): bool
    {
        return !empty($this->config_values?->identifier)
            && !empty($this->config_values?->integrator_id)
            && !empty($this->config_values?->receiver_id)
            && !empty($this->config_values?->receiver_type)
            && !empty($this->config_values?->keepz_public_key)
            && !empty($this->config_values?->integrator_private_key);
    }

    public function savedCardScope(): ?string
    {
        if (config('checkout_payments.keepz_saved_cards') !== true || !$this->isConfigured()) {
            return null;
        }

        return hash('sha256', json_encode([
            $this->baseUrl(), $this->config_values->identifier, $this->config_values->integrator_id,
            $this->config_values->receiver_id,
        ], JSON_THROW_ON_ERROR));
    }

    public function importSavedCard(string $paymentId): void
    {
        $scope = $this->savedCardScope();
        $payment = PaymentRequest::find($paymentId);
        if ($scope === null || !$payment || !$payment->is_paid || $payment->payment_method !== 'keepz'
            || !KeepzOrderSettlement::handles($payment) || KeepzAttemptState::reviewRequired($payment)) {
            return;
        }
        $metadata = $this->getPaymentMetadata($payment);
        $choice = $metadata['keepz_card_choice'] ?? [];
        $order = Order::withoutGlobalScopes()->find($payment->attribute_id);
        if (empty($choice['save']) || ($choice['scope'] ?? null) !== $scope || empty($metadata['keepz_card_consent_at'])
            || !$order || (bool) $order->is_guest || (int) $order->user_id !== (int) $payment->payer_id
            || (int) $order->user_id !== ($choice['owner'] ?? null)) {
            return;
        }

        // A callback can be replayed or lack cardInfo. Fetch the token from the
        // authenticated provider endpoint for the exact, settled payment UUID.
        $card = $this->sendEncryptedRequest('GET', '/api/v1/integrator/card/order-id', [
            'integratorOrderId' => (string) $payment->id,
        ], $payment);
        if (!$card || isset($card['statusCode'])) {
            throw new \RuntimeException('Keepz saved card is not available for import.');
        }
        app(KeepzSavedCards::class)->remember((int) $order->user_id, $scope, $card,
            CarbonImmutable::parse($metadata['keepz_card_consent_at']));
    }

    private function isCurrencySupported(PaymentRequest $payment): bool
    {
        return in_array(strtoupper($payment->currency_code ?? 'GEL'), self::SUPPORTED_CURRENCIES, true);
    }

    private function createKeepzOrder(PaymentRequest $payment, array $payload): ?array
    {
        return $this->sendEncryptedRequest('POST', '/api/integrator/order', $payload, $payment);
    }

    private function buildCreateOrderPayload(PaymentRequest $payment, bool $hostedCheckout = true): array
    {
        $payload = [
            'amount' => round((float) $payment->payment_amount, 2),
            'receiverId' => trim((string) $this->config_values->receiver_id),
            'receiverType' => strtoupper(trim((string) $this->config_values->receiver_type)),
            'integratorId' => trim((string) $this->config_values->integrator_id),
            'integratorOrderId' => (string) $payment->id,
            'currency' => strtoupper($payment->currency_code ?? 'GEL'),
            'successRedirectUri' => $this->paymentRoute('keepz.success', ['payment_id' => $payment->id]),
            'callbackUri' => $this->paymentRoute('keepz.callback', ['payment_id' => $payment->id]),
            'language' => 'KA',
        ];

        if (!KeepzHostedDeclineTrial::omitFailureRedirect(
            (bool) config('checkout_payments.keepz_hosted_decline_trial'),
            (bool) config('checkout_payments.keepz_stay_on_decline_live'),
            $this->isLiveMode,
            (string) app()->environment(),
            (string) $payment->attribute,
            $hostedCheckout
        )) {
            $payload['failRedirectUri'] = $this->paymentRoute('keepz.fail', ['payment_id' => $payment->id]);
        }

        if ($this->shouldSplitPayment($payment)) {
            $splitDetails = $this->buildSplitDetails($payment);

            if ($splitDetails === null) {
                if ($this->shouldFallbackToMainReceiver()) {
                    return $payload;
                }

                throw new KeepzSplitUnavailable();
            }

            $payload['splitDetails'] = $splitDetails;
            $this->rememberSplitDetails($payment, $splitDetails);
        }

        return $payload;
    }

    private function directOptionsFromRequest(Request $request): ?array
    {
        $flow = (string) $request->input('keepz_flow');
        $provider = strtoupper(trim((string) $request->input('keepz_provider', '')));

        if ($flow === 'hosted') {
            return [];
        }

        if ($flow === 'open_banking') {
            if (!in_array($provider, self::OPEN_BANKING_PROVIDERS, true)) {
                return null;
            }

            return ['openBankingLinkProvider' => $provider];
        }

        if ($flow === 'card') {
            $provider = $provider !== '' ? $provider : 'BOG';
            if (!in_array($provider, self::DIRECT_LINK_PROVIDERS, true)) {
                return null;
            }

            return ['directLinkProvider' => $provider];
        }

        if ($flow === 'crypto') {
            $provider = $provider !== '' ? $provider : 'CITYPAY';
            if (!in_array($provider, self::CRYPTO_PROVIDERS, true)) {
                return null;
            }

            return ['cryptoPaymentProvider' => $provider];
        }

        if ($flow === 'installment') {
            $provider = $provider !== '' ? $provider : 'CREDO';
            $personalNumber = preg_replace('/\s+/', '', (string) $request->input('personal_number', '')) ?? '';

            if (!in_array($provider, self::INSTALLMENT_PROVIDERS, true) || !preg_match('/^(\d{9}|\d{11})$/', $personalNumber)) {
                return null;
            }

            return [
                'installmentPaymentProvider' => $provider,
                'personalNumber' => $personalNumber,
                'isForeign' => filter_var($request->input('is_foreign', false), FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return null;
    }

    private function mobileIntentAction(string $flow, bool $hostedFallback): string
    {
        if ($flow === 'open_banking' && !$hostedFallback) {
            return 'external_non_browser';
        }

        return 'bottom_sheet_webview';
    }

    private function shouldSplitPayment(PaymentRequest $payment): bool
    {
        $splitStatus = (string) ($this->config_values?->split_status ?? '0');

        return in_array($splitStatus, ['1', 'true', 'on'], true)
            && in_array((string) $payment->attribute, ['order', 'order_place'], true)
            && !$this->isParcelOrderPayment($payment);
    }

    private function isParcelOrderPayment(PaymentRequest $payment): bool
    {
        if (!in_array((string) $payment->attribute, ['order', 'order_place'], true)) {
            return false;
        }

        return Order::withoutGlobalScopes()
            ->whereKey($payment->attribute_id)
            ->where('order_type', 'parcel')
            ->exists();
    }

    private function shouldFallbackToMainReceiver(): bool
    {
        return in_array((string) ($this->config_values?->split_fallback_to_main_receiver ?? '0'), ['1', 'true', 'on'], true);
    }

    private function buildSplitDetails(PaymentRequest $payment): ?array
    {
        $order = Order::withoutGlobalScopes()
            ->with(['store.disbursement_method', 'store.store_sub'])
            ->find($payment->attribute_id);

        if (!$order || $order->order_type === 'parcel' || !$order->store) {
            $this->logSplitUnavailable($payment, 'order_or_store_not_found');
            return null;
        }

        $vendorReceiver = $this->resolveVendorSplitReceiver($order);
        if ($vendorReceiver === null) {
            $this->logSplitUnavailable($payment, 'vendor_receiver_not_configured');
            return null;
        }

        $mainReceiver = [
            'receiverType' => strtoupper(trim((string) $this->config_values->receiver_type)),
            'receiverIdentifier' => trim((string) $this->config_values->receiver_id),
        ];

        if ($this->sameReceiver($mainReceiver, $vendorReceiver)) {
            $this->logSplitUnavailable($payment, 'vendor_receiver_matches_main_receiver');
            return null;
        }

        $paymentAmount = round((float) $payment->payment_amount, 2);
        $vendorAmount = $this->calculateVendorSplitAmount($order, $paymentAmount);
        $mainAmount = round($paymentAmount - $vendorAmount, 2);

        if ($vendorAmount <= 0 || $mainAmount <= 0) {
            $this->logSplitUnavailable($payment, 'split_amount_not_positive', [
                'vendor_amount' => $vendorAmount,
                'main_amount' => $mainAmount,
            ]);
            return null;
        }

        return [
            [
                'receiverType' => $mainReceiver['receiverType'],
                'receiverIdentifier' => $mainReceiver['receiverIdentifier'],
                'amount' => $mainAmount,
            ],
            [
                'receiverType' => $vendorReceiver['receiverType'],
                'receiverIdentifier' => $vendorReceiver['receiverIdentifier'],
                'amount' => $vendorAmount,
            ],
        ];
    }

    private function rememberSplitDetails(PaymentRequest $payment, array $splitDetails): void
    {
        $mainReceiver = [
            'receiverType' => strtoupper(trim((string) $this->config_values->receiver_type)),
            'receiverIdentifier' => trim((string) $this->config_values->receiver_id),
        ];
        $mainAmount = 0.0;
        $vendorAmount = 0.0;
        $vendorReceiver = null;

        foreach ($splitDetails as $detail) {
            $receiver = [
                'receiverType' => $detail['receiverType'] ?? '',
                'receiverIdentifier' => $detail['receiverIdentifier'] ?? '',
            ];

            if ($this->sameReceiver($mainReceiver, $receiver)) {
                $mainAmount += (float) ($detail['amount'] ?? 0);
                continue;
            }

            $vendorAmount += (float) ($detail['amount'] ?? 0);
            $vendorReceiver = $receiver;
        }

        $metadata = $this->getPaymentMetadata($payment);
        $metadata['keepz_split_requested_at'] = now()->toIso8601String();
        $metadata['keepz_split_main_amount'] = round($mainAmount, 2);
        $metadata['keepz_split_vendor_amount'] = round($vendorAmount, 2);

        if ($vendorReceiver) {
            $metadata['keepz_split_vendor_receiver_type'] = $vendorReceiver['receiverType'];
            $metadata['keepz_split_vendor_receiver_identifier'] = $vendorReceiver['receiverIdentifier'];
        }

        $this->updatePaymentMetadata($payment, $metadata);
    }

    private function resolveVendorSplitReceiver(Order $order): ?array
    {
        $method = $order->store?->disbursement_method
            ?: DisbursementWithdrawalMethod::where('store_id', $order->store_id)->where('is_default', 1)->first();

        if (!$method?->method_fields) {
            return null;
        }

        $fields = json_decode($method->method_fields, true);
        if (!is_array($fields)) {
            return null;
        }

        $normalized = $this->normalizeMethodFields($fields);
        $identifier = $this->firstConfiguredValue($normalized, [
            'keepzreceiveridentifier',
            'keepzreceiverid',
            'receiveridentifier',
            'receiverid',
            'iban',
            'accountiban',
            'accountnumber',
            'accountno',
            'bankaccount',
            'bankaccountnumber',
            'bankaccountno',
        ]);

        if (!$identifier) {
            $identifier = $this->firstGeorgianIbanValue($normalized);
        }

        if (!$identifier) {
            return null;
        }

        $identifier = $this->normalizeReceiverIdentifier($identifier);

        $receiverType = strtoupper((string) ($this->firstConfiguredValue($normalized, [
            'keepzreceivertype',
            'receivertype',
            'type',
        ]) ?? ''));

        if ($receiverType === '' && preg_match('/^GE\d{2}[A-Z]{2}\d{16}$/i', $identifier)) {
            $receiverType = 'IBAN';
        }

        if ($receiverType === '' && Str::isUuid($identifier)) {
            $receiverType = 'BRANCH';
        }

        if (!in_array($receiverType, ['BRANCH', 'IBAN'], true)) {
            return null;
        }

        return [
            'receiverType' => $receiverType,
            'receiverIdentifier' => trim($identifier),
        ];
    }

    private function normalizeMethodFields(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $key => $value) {
            if (is_array($value) && array_key_exists('input_name', $value)) {
                $fieldKey = $value['input_name'] ?? $value['key'] ?? $value['name'] ?? $key;
                $fieldValue = $value['value']
                    ?? $value['input_value']
                    ?? $value['input_data']
                    ?? $value['data']
                    ?? null;

                if (is_scalar($fieldValue)) {
                    $normalizedKey = $this->normalizeMethodFieldKey((string) $fieldKey);
                    $normalized[$normalizedKey] = trim((string) $fieldValue);
                }

                continue;
            }

            if (is_array($value)) {
                $value = $value['value']
                    ?? $value['input_value']
                    ?? $value['input_data']
                    ?? $value['data']
                    ?? null;
            }

            if (!is_scalar($value)) {
                continue;
            }

            $normalizedKey = $this->normalizeMethodFieldKey((string) $key);
            $normalized[$normalizedKey] = trim((string) $value);
        }

        return $normalized;
    }

    private function firstGeorgianIbanValue(array $fields): ?string
    {
        foreach ($fields as $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $candidate = strtoupper(preg_replace('/\s+/', '', trim((string) $value)) ?? '');
            if (preg_match('/^GE\d{2}[A-Z]{2}\d{16}$/', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function normalizeMethodFieldKey(string $key): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $key) ?? $key);
    }

    private function normalizeReceiverIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);

        if (preg_match('/^GE/i', $identifier)) {
            return strtoupper(preg_replace('/\s+/', '', $identifier) ?? $identifier);
        }

        return $identifier;
    }

    private function firstConfiguredValue(array $fields, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $fields[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function calculateVendorSplitAmount(Order $order, float $paymentAmount): float
    {
        $settings = BusinessSetting::whereIn('key', [
            'admin_commission',
            'delivery_charge_comission',
            'dm_tips_status',
        ])->pluck('value', 'key');

        $store = $order->store;
        $storeSub = $store?->store_sub;
        $dmTips = (int) ($settings['dm_tips_status'] ?? 0) === 1 ? (float) $order->dm_tips : 0;
        $commission = $store?->comission !== null ? (float) $store->comission : (float) ($settings['admin_commission'] ?? 0);
        $storeAmount = 0.0;
        $storeCouponDiscountSubsidy = $order->coupon_created_by === 'vendor' ? (float) $order->coupon_discount_amount : 0.0;
        $storeDiscountAmount = $order->discount_on_product_by === 'admin' ? (float) $order->store_discount_amount : 0.0;
        $flashAdminDiscountAmount = (float) $order->flash_admin_discount_amount;
        $flashStoreDiscountAmount = (float) $order->flash_store_discount_amount;
        $refBonusAmount = (float) $order->ref_bonus_amount;

        $orderAmount = (float) $order->order_amount
            - (float) $order->additional_charge
            - (float) $order->extra_packaging_amount
            - (float) $order->delivery_charge
            - (float) $order->total_tax_amount
            - $dmTips
            + $flashAdminDiscountAmount
            + (float) $order->coupon_discount_amount
            + $storeDiscountAmount
            + $flashStoreDiscountAmount
            + $refBonusAmount;

        if ($order->free_delivery_by === 'admin' && $store?->sub_self_delivery) {
            $storeAmount += (float) $order->original_delivery_charge;
        }

        $isSubscription = $store?->store_business_model === 'subscription' && isset($storeSub);
        $commissionOnStoreAmount = $isSubscription ? 0.0 : ($commission ? ($orderAmount / 100) * $commission : 0.0);

        $vendorAmount = $storeAmount
            + $orderAmount
            + (float) $order->total_tax_amount
            + (float) $order->extra_packaging_amount
            - $commissionOnStoreAmount
            - $storeCouponDiscountSubsidy
            - $flashStoreDiscountAmount;

        if ($store?->sub_self_delivery) {
            $vendorAmount += (float) $order->delivery_charge + $dmTips;
        }

        $fullOrderAmount = max((float) $order->order_amount, 0.01);
        if ($paymentAmount < $fullOrderAmount) {
            $vendorAmount *= ($paymentAmount / $fullOrderAmount);
        }

        return round(max(0, min($vendorAmount, $paymentAmount)), 2);
    }

    private function sameReceiver(array $first, array $second): bool
    {
        return strtoupper((string) $first['receiverType']) === strtoupper((string) $second['receiverType'])
            && strcasecmp((string) $first['receiverIdentifier'], (string) $second['receiverIdentifier']) === 0;
    }

    private function logSplitUnavailable(PaymentRequest $payment, string $reason, array $context = []): void
    {
        Log::warning('Keepz split details could not be built', array_merge([
            'payment_request_id' => $payment->id,
            'attribute' => $payment->attribute,
            'attribute_id' => $payment->attribute_id,
            'reason' => $reason,
        ], $context));
    }

    private function getOrderStatusPayload(PaymentRequest $payment): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $response = $this->sendEncryptedRequest('GET', '/api/integrator/order/status', [
            'integratorId' => trim((string) $this->config_values->integrator_id),
            'integratorOrderId' => (string) $payment->id,
        ], $payment);

        if (!is_array($response) || isset($response['statusCode'])) {
            $this->logGatewayResponse('Keepz order status response was not usable', $payment, $response);
            return null;
        }

        // An authenticated provider status lookup must not finalize another order.
        // Keepz documents integratorOrderId as part of every successful status payload.
        if (!KeepzStatusIdentity::matches((string) $payment->id, $response)) {
            Log::error('Keepz status order identity mismatch', [
                'payment_request_id' => $payment->id,
                'provider_order_id' => data_get($response, 'integratorOrderId'),
            ]);
            return null;
        }

        return $response;
    }

    private function sendEncryptedRequest(string $method, string $endpoint, array $payload, ?PaymentRequest $payment = null): ?array
    {
        $envelope = $this->buildEncryptedEnvelope($payload);

        if ($envelope === null) {
            return null;
        }

        $method = strtoupper($method);
        $url = $this->baseUrl() . $endpoint;
        $postBody = null;

        if ($method === 'GET') {
            $queryEnvelope = $envelope;
            $queryEnvelope['aes'] = $envelope['aes'] ? 'true' : 'false';
            $url .= '?' . http_build_query($queryEnvelope, '', '&', PHP_QUERY_RFC3986);
        } else {
            $postBody = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
        }

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            Log::warning('Keepz request failed before response', [
                'endpoint' => $endpoint,
                'integrator_order_id' => $payload['integratorOrderId'] ?? null,
                'curl_error' => $curlError,
            ]);

            return null;
        }

        $decoded = json_decode($response ?: '', true);
        $containsCardData = $endpoint === '/api/v1/integrator/card/order-id' || isset($payload['cardToken']) || isset($payload['saveCard']);

        if (!is_array($decoded)) {
            Log::warning('Keepz returned a non JSON response', [
                'endpoint' => $endpoint,
                'integrator_order_id' => $payload['integratorOrderId'] ?? null,
                'http_code' => $httpCode,
                'body_preview' => $containsCardData ? null : Str::limit((string) $response, 300, ''),
            ]);

            return null;
        }

        if ($httpCode >= 400) {
            Log::warning('Keepz returned an HTTP error', [
                'endpoint' => $endpoint,
                'integrator_order_id' => $payload['integratorOrderId'] ?? null,
                'http_code' => $httpCode,
                'status_code' => data_get($decoded, 'statusCode'),
                'message' => $containsCardData ? null : data_get($decoded, 'message'),
            ]);
        }

        return $this->decodeKeepzResponse($decoded);
    }

    private function buildEncryptedEnvelope(array $payload): ?array
    {
        try {
            $plainText = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $aesKey = random_bytes(32);
            $iv = random_bytes(16);

            $cipherText = openssl_encrypt($plainText, 'AES-256-CBC', $aesKey, OPENSSL_RAW_DATA, $iv);
            if ($cipherText === false) {
                throw new \RuntimeException('AES encryption failed');
            }

            $aesProperties = base64_encode($aesKey) . '.' . base64_encode($iv);
            $publicKey = PublicKeyLoader::load($this->normalizePublicKey((string) $this->config_values->keepz_public_key))
                ->withPadding(RSA::ENCRYPTION_OAEP)
                ->withHash('sha256')
                ->withMGFHash('sha256');

            return [
                'identifier' => trim((string) $this->config_values->identifier),
                'encryptedData' => base64_encode($cipherText),
                'encryptedKeys' => base64_encode($publicKey->encrypt($aesProperties)),
                'aes' => true,
            ];
        } catch (Throwable $exception) {
            Log::error('Keepz request encryption failed', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function decodeKeepzResponse(array $response): ?array
    {
        if (isset($response['encryptedData'], $response['encryptedKeys'])) {
            return $this->decryptEnvelope((string) $response['encryptedData'], (string) $response['encryptedKeys']);
        }

        return $response;
    }

    private function decryptEnvelope(string $encryptedData, string $encryptedKeys): ?array
    {
        try {
            $decodedKeys = base64_decode($encryptedKeys, true);
            $decodedData = base64_decode($encryptedData, true);

            if ($decodedKeys === false || $decodedData === false) {
                throw new \RuntimeException('Invalid base64 response envelope');
            }

            $privateKey = PublicKeyLoader::loadPrivateKey($this->normalizePrivateKey((string) $this->config_values->integrator_private_key))
                ->withPadding(RSA::ENCRYPTION_OAEP)
                ->withHash('sha256')
                ->withMGFHash('sha256');

            $aesProperties = $privateKey->decrypt($decodedKeys);
            $delimiterPosition = strpos($aesProperties, '.');

            if ($delimiterPosition === false) {
                throw new \RuntimeException('Invalid AES property envelope');
            }

            $aesKey = base64_decode(substr($aesProperties, 0, $delimiterPosition), true);
            $iv = base64_decode(substr($aesProperties, $delimiterPosition + 1), true);

            if ($aesKey === false || $iv === false) {
                throw new \RuntimeException('Invalid AES key material');
            }

            $plainText = openssl_decrypt($decodedData, 'AES-256-CBC', $aesKey, OPENSSL_RAW_DATA, $iv);
            if ($plainText === false) {
                throw new \RuntimeException('AES decryption failed');
            }

            $decoded = json_decode($plainText, true);

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable $exception) {
            Log::error('Keepz response decryption failed', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function normalizePublicKey(string $key): string
    {
        return $this->normalizeKey($key, 'PUBLIC KEY');
    }

    private function normalizePrivateKey(string $key): string
    {
        $normalized = $this->normalizeStoredKey($key);

        if (str_contains($normalized, '-----BEGIN')) {
            return $normalized;
        }

        return $this->normalizeKey($normalized, 'PRIVATE KEY');
    }

    private function normalizeKey(string $key, string $label): string
    {
        $normalized = $this->normalizeStoredKey($key);

        if (str_contains($normalized, '-----BEGIN')) {
            return $normalized;
        }

        $body = preg_replace('/\s+/', '', $normalized) ?? $normalized;

        return "-----BEGIN {$label}-----\n" . chunk_split($body, 64, "\n") . "-----END {$label}-----";
    }

    private function normalizeStoredKey(string $key): string
    {
        $normalized = str_replace('\\n', "\n", trim($key));

        if (str_contains($normalized, '-----BEGIN') && substr_count($normalized, "\n") < 2) {
            if (preg_match('/(-----BEGIN [^-]+-----)(.*)(-----END [^-]+-----)/s', $normalized, $matches)) {
                $body = preg_replace('/\s+/', '', $matches[2]) ?? $matches[2];

                return $matches[1] . "\n" . chunk_split($body, 64, "\n") . $matches[3];
            }
        }

        return $normalized;
    }

    private function extractBodyPayload(Request $request): array
    {
        $rawBody = trim((string) $request->getContent());

        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $bodyParameters = $request->request->all();

        return is_array($bodyParameters) ? $bodyParameters : [];
    }

    private function resolvePaymentFromRequest(Request $request, array $payload = []): ?PaymentRequest
    {
        $paymentId = $request->query('payment_id')
            ?? $request->input('payment_id')
            ?? data_get($payload, 'integratorOrderId')
            ?? data_get($payload, 'integrator_order_id')
            ?? data_get($payload, 'order.integratorOrderId');

        if (!is_string($paymentId) || !Str::isUuid($paymentId)) {
            return null;
        }

        return $this->payment::where(['id' => $paymentId])->first();
    }

    private function paymentRoute(string $route, array $parameters = []): string
    {
        $url = route($route, $parameters, true);

        return preg_replace('/^http:\/\//i', 'https://', $url) ?? $url;
    }

    private function baseUrl(): string
    {
        return $this->isLiveMode ? self::LIVE_API_BASE_URL : self::TEST_API_BASE_URL;
    }

    private function redirectUrlFromResponse(?array $response): ?string
    {
        $url = data_get($response, 'urlForQR')
            ?? data_get($response, 'redirectUrl')
            ?? data_get($response, 'checkoutUrl')
            ?? data_get($response, 'url');

        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private function checkoutTitle(PaymentRequest $payment): string
    {
        $metadata = $this->getPaymentMetadata($payment);
        $businessName = data_get($metadata, 'business_name');

        return is_string($businessName) && $businessName !== '' ? $businessName : 'Mili';
    }

    private function normalizeStatus(?string $status): ?string
    {
        if ($status === null || trim($status) === '') {
            return null;
        }

        return strtolower(str_replace([' ', '-'], '_', trim($status)));
    }

    private function isFailureStatus(?string $status): bool
    {
        return in_array($this->normalizeStatus($status), ['failed', 'failure', 'canceled', 'cancelled', 'expired'], true);
    }

    private function processKeepzStatus(PaymentRequest $payment, array $payload): ?string
    {
        $status = $this->normalizeStatus(data_get($payload, 'status') ?? data_get($payload, 'orderStatus'));

        if ($status === 'success') {
            if (!$this->matchesPaymentRequest($payment, $payload)) {
                return 'amount_or_currency_mismatch';
            }

            if (KeepzOrderSettlement::handles($payment)) {
                app(KeepzOrderSettlement::class)->settle($payment, $payload);
                return $status;
            }

            if (KeepzCashCollectionSettlement::handles($payment) || KeepzWalletSettlement::handles($payment)) {
                // Never publish is_paid before the cash/wallet ledger and its
                // payment-specific receipt commit. Hook errors roll back all
                // bookkeeping and can be retried by the verified callback.
                DB::transaction(function () use ($payment, $payload): void {
                    $locked = $this->payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                    $updated = $this->finalizeSuccessfulPayment($locked, $payload);
                    if ($updated !== null) {
                        $this->callSuccessHook($updated);
                    }
                }, 3);

                return $status;
            }

            $updatedPayment = $this->finalizeSuccessfulPayment($payment, $payload);

            if ($updatedPayment) {
                $this->callSuccessHook($updatedPayment);
            }

            return $status;
        }

        if ($this->isFailureStatus($status)) {
            $failedPayment = $this->finalizeFailedPayment($payment, $this->transactionIdFromPayload($payment, $payload), $status);

            if ($failedPayment) {
                $this->callFailureHook($failedPayment);
            }
        }

        return $status;
    }

    private function finalizeSuccessfulPayment(PaymentRequest $payment, array $payload): ?PaymentRequest
    {
        $transactionId = $this->transactionIdFromPayload($payment, $payload);

        $updatedRows = $this->payment::where(['id' => $payment->id])
            ->where(['is_paid' => 0])
            ->update([
                'payment_method' => 'keepz',
                'is_paid' => 1,
                'transaction_id' => $transactionId,
            ]);

        if ($updatedRows !== 1) {
            return null;
        }

        $updatedPayment = $this->payment::where(['id' => $payment->id])->first();

        if ($updatedPayment) {
            $metadata = $this->getPaymentMetadata($updatedPayment);
            $metadata['keepz_paid_at'] = now()->toIso8601String();
            $metadata['keepz_status_response'] = $this->safeGatewayPayload($payload);
            $this->updatePaymentMetadata($updatedPayment, $metadata);
        }

        return $updatedPayment;
    }

    private function finalizeFailedPayment(PaymentRequest $payment, ?string $transactionId, ?string $status): ?PaymentRequest
    {
        return KeepzFailureFinalizer::claim($payment, $transactionId, $status);
    }

    private function transactionIdFromPayload(PaymentRequest $payment, array $payload): string
    {
        $transactionId = data_get($payload, 'orderId')
            ?? data_get($payload, 'transactionId')
            ?? data_get($payload, 'transactions.0.id')
            ?? data_get($payload, 'transactions.0.transactionId')
            ?? data_get($payload, 'integratorOrderId');

        return (string) ($transactionId ?: $payment->id);
    }

    private function matchesPaymentRequest(PaymentRequest $payment, array $payload): bool
    {
        $actualAmount = data_get($payload, 'amount') ?? data_get($payload, 'acquiringAmount');
        $actualCurrency = data_get($payload, 'initialCurrency') ?? data_get($payload, 'currency');

        if ($actualAmount !== null && !KeepzMoney::same($actualAmount, $payment->payment_amount)) {
            Log::error('Keepz successful payment amount mismatch', [
                'payment_request_id' => $payment->id,
                'expected_amount' => $payment->payment_amount,
                'actual_amount' => $actualAmount,
            ]);

            return false;
        }

        if ($actualCurrency !== null && strtoupper((string) $actualCurrency) !== strtoupper($payment->currency_code ?? 'GEL')) {
            Log::error('Keepz successful payment currency mismatch', [
                'payment_request_id' => $payment->id,
                'expected_currency' => $payment->currency_code,
                'actual_currency' => $actualCurrency,
            ]);

            return false;
        }

        return true;
    }

    private function callSuccessHook(PaymentRequest $payment): void
    {
        if (function_exists($payment->success_hook)) {
            try {
                call_user_func($payment->success_hook, $payment);
            } catch (Throwable $exception) {
                Log::error('Keepz success hook failed', [
                    'payment_id' => $payment->id,
                    'hook' => $payment->success_hook,
                    'exception' => $exception->getMessage(),
                ]);

                throw $exception;
            }
        }
    }

    private function callFailureHook(?PaymentRequest $payment): void
    {
        if (isset($payment) && function_exists($payment->failure_hook)) {
            try {
                call_user_func($payment->failure_hook, $payment);
            } catch (Throwable $exception) {
                Log::error('Keepz failure hook failed', [
                    'payment_id' => $payment->id,
                    'hook' => $payment->failure_hook,
                    'exception' => $exception->getMessage(),
                ]);

                throw $exception;
            }
        }
    }

    private function getPaymentMetadata(PaymentRequest $payment): array
    {
        $metadata = json_decode($payment->additional_data ?? '[]', true);

        return is_array($metadata) ? $metadata : [];
    }

    private function updatePaymentMetadata(PaymentRequest $payment, array $metadata): void
    {
        DB::transaction(function () use ($payment, $metadata): void {
            $current = PaymentRequest::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (!$current) {
                return;
            }
            $existing = $this->getPaymentMetadata($current);
            $merged = array_replace($existing, $metadata);
            if (!empty($existing['keepz_creation_interrupted_at'])) {
                // A late create worker may still have a snapshot marked in-flight.
                $merged['keepz_creation_inflight'] = false;
                $merged['keepz_creation_unknown'] = true;
                $merged['keepz_creation_interrupted_at'] = $existing['keepz_creation_interrupted_at'];
            }
            foreach (['keepz_paid_at', 'keepz_recovery_paid_at', 'keepz_failure_handled', 'keepz_failure_status', 'keepz_recovery_terminal_at', 'keepz_settlement_review_required'] as $key) {
                if (!empty($existing[$key])) {
                    $merged[$key] = $existing[$key];
                }
            }
            $encodedMetadata = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            PaymentRequest::query()->whereKey($payment->id)->update(['additional_data' => $encodedMetadata]);
            $payment->additional_data = $encodedMetadata;
        }, 1);
    }

    private function safeGatewayPayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        unset($payload['encryptedData'], $payload['encryptedKeys'], $payload['cardInfo'], $payload['cardToken'], $payload['token']);
        unset($payload['urlForQR'], $payload['redirectUrl'], $payload['checkoutUrl'], $payload['url']);

        return $payload;
    }

    private function logGatewayResponse(string $message, PaymentRequest $payment, ?array $response): void
    {
        Log::warning($message, [
            'payment_request_id' => $payment->id,
            'payment_amount' => $payment->payment_amount,
            'currency' => $payment->currency_code,
            'status' => data_get($response, 'status'),
            'status_code' => data_get($response, 'statusCode'),
            'message' => data_get($response, 'message'),
        ]);
    }
}
