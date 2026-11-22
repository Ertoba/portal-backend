<?php

namespace App\Services\System;

use App\Models\NotificationMessage;
use App\Services\BaseService;
use App\Support\Notification\NotificationLocale;

class NotificationMessageService extends BaseService
{
    private const ORDER_STATUS_KEYS = [
        'pending' => 'order_pending_message',
        'confirmed' => 'order_confirmation_msg',
        'processing' => 'order_processing_message',
        'picked_up' => 'order_handover_message',
        'handover' => 'out_for_delivery_message',
        'delivered' => 'order_delivered_message',
        'delivery_boy_delivered' => 'delivery_boy_delivered_message',
        'accepted' => 'delivery_boy_assign_message',
        'canceled' => 'order_cancled_message',
        'refunded' => 'order_refunded_message',
        'refund_request_canceled' => 'refund_request_canceled',
        'offline_verified' => 'offline_order_accept_message',
        'offline_denied' => 'offline_order_deny_message',
    ];

    public function forOrderStatus(mixed $status, mixed $moduleType, ?string $locale = 'en'): mixed
    {
        $locale = NotificationLocale::normalize($locale);
        $key = self::ORDER_STATUS_KEYS[$status] ?? null;

        if (! $key) {
            return 0;
        }

        $data = NotificationMessage::with([
            'translations' => fn ($query) => $query->where('locale', $locale),
        ])->where('module_type', $moduleType)->where('key', $key)->first();

        if (! $data) {
            return false;
        }

        return $this->localizedStatusMessage($data, $locale);
    }

    public function localizedStatusMessage(NotificationMessage $data, string $locale): mixed
    {
        $fallback = in_array($data->key, self::ORDER_STATUS_KEYS, true) ? 'status.'.$data->key : null;

        return $this->localizedTemplate($data, $locale, $fallback);
    }

    public function localizedTemplate(NotificationMessage $data, string $locale, ?string $fallback = null): mixed
    {
        if ($data->status == 0) {
            return 0;
        }

        $locale = NotificationLocale::normalize($locale);
        $base = $data->getRawOriginal('message');
        foreach ($data->translations as $translation) {
            if ($translation->locale === $locale && $translation->key === $data->key
                && trim((string) $translation->value) !== ''
                && ($locale === 'en' || trim((string) $translation->value) !== trim((string) $base))) {
                return $translation->value;
            }
        }

        // English is the editable base template. Do not accidentally invoke the model's
        // accessor here: it reads the sender's/global locale, not the recipient's locale.
        if ($locale === 'en' && trim((string) $base) !== '') {
            return $base;
        }

        if ($fallback !== null) {
            return NotificationLocale::text($fallback, ['order_id' => '{orderId}', 'user_name' => '{userName}'], $locale);
        }

        return $base;
    }

    public function isEnabled(string $key): bool
    {
        return NotificationMessage::where('key', $key)->where('status', 1)->exists();
    }

    public function findEnabledWithTranslations(string $key, string $locale): ?NotificationMessage
    {
        return NotificationMessage::with(['translations' => fn ($query) => $query->where('locale', $locale)])
            ->where('key', $key)
            ->where('status', 1)
            ->first();
    }
}
