<?php

namespace App\Support\Notification\Messages;

use App\Services\System\CurrencyService;
use App\Support\Notification\NotificationLocale;

trait CustomerMessages
{
    public static function referralWalletCredit(mixed $amount, ?string $referredName, array $extra = []): array
    {
        return NotificationLocale::message('congratulations', 'referral_credit', [
            'amount' => app(CurrencyService::class)->format($amount), 'name' => $referredName,
        ], array_merge($extra, ['type' => 'referral_code']));
    }
    public static function loyaltyPointsEarned(mixed $points, array $extra = []): array
    {
        return NotificationLocale::message('congratulations', 'loyalty_credit', ['points' => $points], array_merge($extra, ['type' => 'loyalty_point']));
    }
    public static function cashbackCredited(mixed $amount, array $extra = []): array
    {
        return NotificationLocale::message('cashback_title', 'cashback_body', ['amount' => $amount], array_merge($extra, ['type' => 'cashback']));
    }
    public static function cashbackCreditedWithAmountPlaceholder(mixed $amount, array $extra = []): array
    {
        return self::cashbackCredited($amount, $extra);
    }
    public static function referralCodeUsed(string $firstName, string $lastName): array
    {
        return NotificationLocale::message('referral_used_title', 'referral_used_body', ['name' => trim($firstName.' '.$lastName)], ['order_id' => 1, 'type' => 'referral_code']);
    }
    public static function orderReadyOtp($order): array
    {
        return NotificationLocale::message('otp_title', 'otp_body', [
            'otp' => (string) $order->otp, 'order_id' => (string) $order->id,
        ], ['order_id' => $order->id, 'type' => 'otp'], NotificationLocale::forOrder($order));
    }
    public static function parcelDeliveryChargeRefunded($order, bool $toWallet): array
    {
        return NotificationLocale::message('refund_title', $toWallet ? 'parcel_refund_wallet' : 'parcel_refund_manual', [],
            ['order_id' => $order->id, 'type' => 'order_status', 'order_status' => $order->order_status], NotificationLocale::forOrder($order));
    }
    public static function proCustomerSubscription(string $title, string $description, string $type, mixed $dataId): array
    {
        return [
            'title' => $title,
            'description' => $description,
            'image' => '',
            'type' => $type,
            'data_id' => (string) $dataId,
        ];
    }
    public static function fundAddedToWallet(): array
    {
        return NotificationLocale::message('fund_title', 'fund_body', [], ['type' => 'add_fund', 'order_status' => '']);
    }
    public static function orderRefundApproved($order): array
    {
        return NotificationLocale::message('refund_title', 'refund_approved', [],
            ['order_id' => $order->id, 'type' => 'order_status', 'order_status' => $order->order_status], NotificationLocale::forOrder($order));
    }
    public static function orderRefundRejected($order): array
    {
        return NotificationLocale::message('refund_rejected_title', 'refund_rejected', [],
            ['order_id' => $order->id, 'type' => 'order_status', 'order_status' => $order->order_status], NotificationLocale::forOrder($order));
    }
    public static function monthlyOrderReminder(string $title, string $body, mixed $orderId, mixed $dataId): array
    {
        return [
            'title' => $title,
            'description' => $body,
            'body' => $body,
            'image' => '',
            'type' => 'monthly_order_reminder',
            'order_id' => (string) $orderId,
            'data_id' => (string) $dataId,
        ];
    }
    public static function offlinePaymentInfoUpdated($order): array
    {
        return NotificationLocale::message('payment_title', 'payment_updated', [],
            ['order_id' => $order->id, 'type' => 'order_status'], NotificationLocale::forOrder($order));
    }
    public static function posOrderWalletDebited($order): array
    {
        return NotificationLocale::message('pos_debit_title', 'pos_debit_body', [
            'amount' => app(CurrencyService::class)->format($order->order_amount), 'order_id' => $order->id,
        ], ['order_id' => $order->id, 'type' => 'add_fund'], NotificationLocale::forOrder($order));
    }
    public static function offlinePaymentApproved($order, mixed $description): array
    {
        return NotificationLocale::message('offline_approved_title', null, [],
            ['order_id' => $order->id, 'type' => 'order_status', 'description' => $description ?: ' '], NotificationLocale::forOrder($order));
    }
    public static function offlinePaymentRejected($order, mixed $description, mixed $note = null): array
    {
        return NotificationLocale::message('offline_rejected_title', null, [],
            ['order_id' => $order->id, 'type' => 'order_status', 'description' => $description ?? $note], NotificationLocale::forOrder($order));
    }
}
