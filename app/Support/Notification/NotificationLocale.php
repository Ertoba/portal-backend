<?php

namespace App\Support\Notification;

use App\Models\User;
use App\Support\Notification\Fcm\FcmTokenResolver;
use Illuminate\Support\Facades\Lang;

/** Render system text for the recipient, never the admin/courier sending the event. */
final class NotificationLocale
{
    public const SPEC = '_notification_localization';

    public static function normalize(mixed $locale): string
    {
        $locale = strtolower(str_replace('_', '-', trim(is_string($locale) ? $locale : '')));
        $language = explode('-', $locale)[0];

        return in_array($language, ['en', 'ka', 'ru', 'ar', 'bn'], true) ? $language : 'en';
    }

    public static function forOrder($order): string
    {
        return self::normalize($order?->is_guest ? app()->getLocale() : ($order?->customer?->current_language_key ?? 'en'));
    }

    public static function text(string $key, array $replace = [], mixed $locale = null): string
    {
        return (string) Lang::get('notifications.'.$key, $replace, self::normalize($locale ?? app()->getLocale()));
    }

    public static function message(string $title, ?string $description, array $replace = [], array $extra = [], mixed $locale = null): array
    {
        $data = NotificationMessages::make('', $extra['description'] ?? '', $extra);
        $data[self::SPEC] = ['title' => $title, 'description' => $description, 'replace' => $replace];

        // Keep the explicit keys only until the recipient is known. They are not sent to FCM.
        return self::render($data, $locale ?? app()->getLocale(), stripSpec: false);
    }

    public static function render(array $data, mixed $locale, bool $stripSpec = true): array
    {
        $spec = $data[self::SPEC] ?? null;
        if (! is_array($spec)) {
            return $data;
        }

        foreach (['title', 'description'] as $field) {
            if (is_string($spec[$field] ?? null)) {
                $data[$field] = self::text($spec[$field], $spec['replace'] ?? [], $locale);
            }
        }

        if ($stripSpec) {
            unset($data[self::SPEC]);
        }

        return $data;
    }

    public static function forCustomer(mixed $userId, array $data): array
    {
        if (! isset($data[self::SPEC])) {
            return $data;
        }

        if (blank($userId) || is_bool($userId) || (is_numeric($userId) && (int) $userId <= 0)) {
            unset($data[self::SPEC]);
            return $data;
        }

        // Only fetch this already-authorized recipient's language. Do not hydrate User:
        // its retrieved observer can run subscription-expiry writes/notifications.
        $locale = User::withoutGlobalScopes()->whereKey($userId)->toBase()->value('current_language_key');

        return self::render($data, $locale);
    }

    public static function forCustomerToken(mixed $token, array $data): array
    {
        if (! isset($data[self::SPEC])) {
            return $data;
        }

        if (! FcmTokenResolver::isUsable($token)) {
            unset($data[self::SPEC]);
            return $data;
        }

        $locale = User::withoutGlobalScopes()->where('cm_firebase_token', $token)->toBase()->value('current_language_key');

        // Guests have no persisted profile language; keep their explicit builder locale.
        if ($locale === null) {
            unset($data[self::SPEC]);
            return $data;
        }

        return self::render($data, $locale);
    }
}
