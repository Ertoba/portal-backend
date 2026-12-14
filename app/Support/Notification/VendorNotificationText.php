<?php

namespace App\Support\Notification;

final class VendorNotificationText
{
    public static function localize(array $payload, string $locale): array
    {
        if (NotificationLocale::normalize($locale) !== 'ka') {
            return $payload;
        }

        $catalog = self::catalog();
        $type = $payload['type'] ?? null;
        $orderId = $payload['order_id'] ?? null;
        $isOrder = in_array($type, $catalog['orderTypes'] ?? [], true)
            || (($type === null || $type === '') && is_scalar($orderId)
                && preg_match('/^[1-9][0-9]*$/D', (string) $orderId));
        $phrases = $isOrder ? ($catalog['order'] ?? []) : (
            is_string($type) ? ($catalog['system'][$type] ?? []) : []
        );

        foreach (['title', 'description'] as $field) {
            $text = $payload[$field] ?? null;
            if (! is_string($text)) {
                continue;
            }
            $exact = $phrases[self::normalize($text)] ?? null;
            if ($exact !== null) {
                $payload[$field] = $exact;
                continue;
            }

            if ($isOrder && preg_match('/^(#?[0-9]+)(?:\s*[:\x{2013}\x{2014}-]\s*|\s+)(.+)$/uD', trim($text), $match)) {
                $translated = $phrases[self::normalize($match[2])] ?? null;
                if ($translated !== null) {
                    $payload[$field] = $match[1].' · '.$translated;
                }
            } elseif (in_array($type, ['bundle', 'zone'], true) && str_contains($text, ':')) {
                [$lead, $name] = explode(':', $text, 2);
                $translated = $phrases[self::normalize($lead)] ?? null;
                if ($translated !== null) {
                    $payload[$field] = $translated.':'.$name;
                }
            }
        }

        return $payload;
    }

    private static function normalize(string $text): string
    {
        $text = rtrim(trim($text), '.!?');
        return preg_replace('/\s+/u', ' ', strtolower($text)) ?? $text;
    }

    private static function catalog(): array
    {
        static $catalog;
        return $catalog ??= json_decode(
            file_get_contents(resource_path('notifications/vendor_notification_ka.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
