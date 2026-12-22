<?php

namespace App\Services\Order;

use App\CentralLogics\Helpers;
use App\Models\Order;
use App\Support\Notification\Fcm\FcmTokenResolver;
use App\Support\Notification\NotificationMessages;
use App\Support\Notification\SendNotification;
use App\Support\Settings\BusinessRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OrderDeliveryOtp
{
    private const RESEND_SECONDS = 60;

    public static function matches(Order $order, mixed $code): bool
    {
        return (is_string($code) || is_int($code))
            && preg_match('/^[0-9]{4}$/D', (string) $code)
            && (string) $order->otp === (string) $code;
    }

    public function send(Order $order, bool $onPickup = false): bool
    {
        if ($order->order_status !== 'picked_up' || !in_array($order->order_type, ['parcel', 'delivery'], true)
            || !preg_match('/^[0-9]{4}$/D', (string) $order->otp) || !BusinessRules::deliveryVerificationEnabled()) {
            return false;
        }

        $sms = $this->dispatchOnce($order, 'sms', fn () => Helpers::sendOrderDeliveryVerificationOtp($order) === 'success');

        // Older couriers do not request a code when opening the verification sheet.
        // Fall back to push at pickup, otherwise leave the push for handover.
        if ($onPickup && $sms) {
            return true;
        }

        $push = $this->dispatchOnce($order, 'push', fn () => $this->push($order));

        return $sms || $push;
    }

    private function push(Order $order): bool
    {
        if (!SendNotification::channelEnabled('customer', 'customer_delivery_verification', 'push_notification_status')) {
            return false;
        }

        $token = $order->is_guest ? $order->guest?->fcm_token : $order->customer?->cm_firebase_token;
        if (!FcmTokenResolver::isUsable($token)) {
            return false;
        }

        $message = NotificationMessages::orderReadyOtp($order);
        if (!SendNotification::sendToDevice($token, $message)) {
            return false;
        }

        // Guest IDs and registered customer IDs are in different namespaces.
        if (!$order->is_guest) {
            SendNotification::saveNotificationForCustomer($order->user_id, $message);
        }

        return true;
    }

    private function dispatchOnce(Order $order, string $channel, callable $dispatch): bool
    {
        // Pickup, opening the sheet and retry may overlap. Only cache an accepted
        // dispatch, never the code, destination or a failed attempt.
        $key = "order-delivery-otp:{$order->id}:{$channel}";
        try {
            return Cache::lock($key.':lock', 45)->get(function () use ($key, $dispatch) {
                if (Cache::has($key)) {
                    return true;
                }
                if (!$dispatch()) {
                    return false;
                }
                Cache::put($key, true, self::RESEND_SECONDS);

                return true;
            });
        } catch (Throwable $error) {
            Log::warning('order.delivery_otp.dispatch_failed', [
                'order_id' => $order->id,
                'channel' => $channel,
                'exception' => $error::class,
            ]);

            return false;
        }
    }
}
