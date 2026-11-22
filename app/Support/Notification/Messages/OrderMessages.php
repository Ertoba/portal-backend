<?php

namespace App\Support\Notification\Messages;

use App\Support\Notification\NotificationLocale;

trait OrderMessages
{
    public static function newOrder($order = null, array $extra = []): array
    {
        return self::make(
            translate('Order notification'),
            translate('New order alert, confirm to proceed'),
            array_merge([
                'type' => 'new_order',
                'order_id' => $order?->id ?? '',
                'module_id' => $order?->module_id ?? '',
                'order_type' => $order?->order_type ?? '',
            ], $extra),
        );
    }
    public static function orderStatus($order, string $description, array $extra = [], ?string $locale = null): array
    {
        return NotificationLocale::message('order_title', null, [],
            array_merge(['type' => 'order_status', 'order_id' => $order?->id ?? '', 'description' => $description], $extra),
            $locale ?? app()->getLocale());
    }
}
