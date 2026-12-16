<?php

namespace App\Http\Controllers;

use App\CentralLogics\Helpers;
use App\Models\User;
use App\Models\Order;
use Illuminate\Http\Request;
use App\Models\BusinessSetting;
use App\Library\Payer;
use App\Services\Payment\PaymentLinkService;
use App\Traits\Payment\PaymentTrait;
use App\Library\Receiver;
use App\Library\Payment as PaymentInfo;
use App\Models\PaymentRequest;
use App\Services\CheckoutReservationService;
use App\Support\Payment\KeepzWebUrls;
use App\Support\Payment\KeepzAttemptState;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function __construct(){
        if (is_dir('App\Traits') && trait_exists('App\Traits\Payment\PaymentTrait')) {
            $this->extendWithPaymentGatewayTrait();
        }
    }

    private function extendWithPaymentGatewayTrait()
    {
        $extendedControllerClass = $this->generateExtendedControllerClass();
        eval($extendedControllerClass);
    }

    private function generateExtendedControllerClass()
    {
        $baseControllerClass = get_class($this);
        $traitClassName = 'App\Traits\Payment\PaymentTrait';

        $extendedControllerClass = "
            class ExtendedController extends $baseControllerClass {
                use $traitClassName;
            }
        ";

        return $extendedControllerClass;
    }
    public function payment(Request $request)
    {
        if ($request->input('payment_method') !== 'keepz') {
            return $this->buildPayment($request);
        }
        // Keep the shipped mobile wire format, but serialize it against the
        // same order cancellation/expiry gate as the new authenticated web API.
        return DB::transaction(function () use ($request) {
            $order = Order::withoutGlobalScopes()->where('id', $request->input('order_id'))
                ->where('user_id', $request->input('customer_id'))->lockForUpdate()->first();
            if (!$order || !app(CheckoutReservationService::class)->allowsPaymentCreation($order)) {
                return response()->json(['state' => $order?->payment_status === 'paid' ? 'paid' : 'blocked', 'message' => 'This order cannot start another payment.'], 409);
            }
            $callback = $request->input('callback');
            if ($callback !== null
                && !($request->attributes->get('mili_native_keepz_order_return') === true
                    && $callback === 'mili-customer://payment-return/checkout-order')
                && KeepzWebUrls::legacyReturnUrl($callback, (int) $order->id) === null) {
                return response()->json(['message' => 'Invalid payment return address.'], 422);
            }
            app(CheckoutReservationService::class)->register($order);
            $attempts = PaymentRequest::query()->whereIn('attribute', ['order','order_place'])
                ->where('attribute_id', $order->id)->lockForUpdate()->get();
            foreach ($attempts as $attempt) {
                if (KeepzAttemptState::reviewRequired($attempt)) return response()->json(['state' => 'review'], 409);
                if ((bool) $attempt->is_paid) return response()->json(['state' => 'paid'], 409);
                if ($attempt->payment_method !== 'keepz') return response()->json(['state' => 'unknown'], 409);
            }
            $active = $attempts->filter(fn ($attempt) => !KeepzAttemptState::closedForReplacement($attempt));
            if ($active->count() > 1) return response()->json(['state' => 'unknown'], 409);
            if ($existing = $active->first()) {
                return redirect(url('payment/keepz/pay/?payment_id='.$existing->id));
            }
            // Do not inherit an arbitrary callback left in a previous session.
            session()->forget('callback');
            return $this->buildPayment($request);
        }, 1);
    }

    private function buildPayment(Request $request)
    {
        if ($request->has('callback') && !$request->attributes->get('mili_native_keepz_order_return')) {
            Order::where(['id' => $request->order_id])->update(['callback' => $request['callback']]);
        }

        session()->put('customer_id', $request['customer_id']);
        session()->put('payment_platform', $request['payment_platform']);
        session()->put('order_id', $request->order_id);

        $order = Order::where(['id' => $request->order_id, 'user_id' => $request['customer_id']])->first();
        if(!$order){
            return response()->json(['errors' => ['code' => 'order-payment', 'message' => 'Data not found']], 403);
        }
        if($order->is_guest){
            $customer_details = json_decode($order['delivery_address'],true);
        }else{
            $customer = User::withoutGlobalScope(\App\Scopes\HostScope::class)->find($request['customer_id']);
        }

        if ($order->is_guest) {
            $address = json_decode($order['delivery_address'],true);
            $customer = collect([
                'first_name' => $address['contact_person_name'],
                'last_name' => '',
                'phone' => $address['contact_person_number'],
                'email' => $address['contact_person_email'],
            ]);

        } else {
            $customer = User::withoutGlobalScope(\App\Scopes\HostScope::class)->find($request['customer_id']);
            if (!$customer) {
                return response()->json(['errors' => ['message' => translate('No data found')]], 403);
            }
            $customer = collect([
                'first_name' => $customer['f_name'],
                'last_name' => $customer['l_name'],
                'phone' => $customer['phone'],
                'email' => $customer['email'],
            ]);
        }


        if (session()->has('payment_method') == false) {
            session()->put('payment_method', 'ssl_commerz_payment');
        }

        $order_amount = $order->order_amount - $order->partially_paid_amount;

        if (!isset($customer)) {
            return response()->json(['errors' => ['message' => translate('No data found')]], 403);
        }

        if (!isset($order_amount)) {
            return response()->json(['errors' => ['message' => 'Amount not found']], 403);
        }

        if (!$request->has('payment_method')) {
            return response()->json(['errors' => ['message' => 'Payment not found']], 403);
        }

        $payer = new Payer($customer['first_name'].' '.$customer['last_name'], $customer['email'], $customer['phone'], '');

        $currency=Helpers::get_business_settings('currency', false);

        $store_logo= BusinessSetting::where(['key' => 'logo'])->first();
        $additional_data = [
            'business_name' => Helpers::get_business_settings('business_name', false),
            'business_logo' => \App\CentralLogics\Helpers::get_full_url('business',$store_logo?->value,$store_logo?->storage[0]?->value ?? 'public' )
        ];
        if ($request->payment_method === 'keepz') {
            $additional_data['keepz_intent_prepared_at'] = now()->toIso8601String();
        }

        $payment_info = new PaymentInfo(
            success_hook: 'order_place',
            failure_hook: 'order_failed',
            currency_code: $currency,
            payment_method: $request->payment_method,
            payment_platform: $request['payment_platform'],
            payer_id: $request['customer_id'],
            receiver_id: '100',
            additional_data: $additional_data,
            payment_amount: $order_amount,
            external_redirect_link: $request->has('callback')?$request['callback']:session('callback'),
            attribute: 'order',
            attribute_id: $order->id
        );

        $receiver_info = new Receiver('receiver_name','example.png');

        $redirect_link = PaymentLinkService::generateLink($payer, $payment_info, $receiver_info);

        return redirect($redirect_link);

    }

    public function keepzMobileIntent(Request $request)
    {
        if (!$request->filled('order_id') || !$request->filled('customer_id')) {
            return response()->json([
                'message' => 'Keepz payment could not be initialized',
            ], 400);
        }

        $request->merge([
            'payment_method' => 'keepz',
            'payment_platform' => 'app',
        ]);
        if ($request->boolean('native_keepz_order_return')) {
            $request->attributes->set('mili_native_keepz_order_return', true);
            $request->merge(['callback' => 'mili-customer://payment-return/checkout-order']);
        }

        $redirect = $this->payment($request);
        if (!method_exists($redirect, 'getTargetUrl')) {
            return $redirect;
        }

        $targetUrl = $redirect->getTargetUrl();
        $query = parse_url($targetUrl, PHP_URL_QUERY);
        parse_str((string) $query, $parameters);
        $paymentId = $parameters['payment_id'] ?? null;

        if (!$paymentId) {
            return response()->json([
                'message' => 'Keepz payment could not be initialized',
            ], 422);
        }

        return app(\App\Http\Controllers\KeepzPaymentController::class)
            ->mobileIntentById((string) $paymentId, $request);
    }

    public function success()
    {
        $order = Order::where(['id' => session('order_id'), 'user_id'=>session('customer_id')])->first();
        if (isset($order) && $order->callback != null) {
            return redirect($order->callback . '&status=success');
        }
        return response()->json(['message' => 'Payment succeeded'], 200);
    }

    public function fail()
    {
        $order = Order::where(['id' => session('order_id'), 'user_id'=>session('customer_id')])->first();
        if (isset($order) && $order->callback != null) {
            return redirect($order->callback . '&status=fail');
        }
        return response()->json(['message' => 'Payment failed'], 403);
    }
    public function cancel(Request $request)
    {
        $order = Order::where(['id' => session('order_id'), 'user_id'=>session('customer_id')])->first();
        if (isset($order) && $order->callback != null) {
            return redirect($order->callback . '&status=fail');
        }
        return response()->json(['message' => 'Payment failed'], 403);
    }

}
