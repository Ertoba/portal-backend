<?php

namespace App\Support\Payment;

/** Explicit HTTPS origins only; never accept an arbitrary callback or provider URL. */
final class KeepzWebUrls
{
    public static function checkoutHosts(): array
    {
        return array_values(array_filter(array_unique(array_map('strtolower',
            (array) config('checkout_payments.keepz_checkout_hosts', ['app.keepz.me']))),
            fn ($host) => is_string($host) && preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/D', $host)));
    }

    public static function checkout(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass'])
            && (!isset($parts['port']) || $parts['port'] === 443)
            && in_array(strtolower($parts['host'] ?? ''), self::checkoutHosts(), true);
    }

    public static function returnUrl(?string $url, int $orderId): ?string
    {
        $base = rtrim((string) config('checkout_payments.web_origin', config('app.url')), '/');
        $origin = parse_url($base);
        if (!is_array($origin) || ($origin['scheme'] ?? '') !== 'https' || empty($origin['host'])) {
            return null;
        }
        $fallback = $base.'/checkout?keepz_order='.$orderId;
        $parts = parse_url($url ?: $fallback);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || !empty($parts['user']) || !empty($parts['pass']) || isset($parts['fragment'])
            || strtolower($parts['host'] ?? '') !== strtolower($origin['host'])
            || ($parts['port'] ?? 443) !== ($origin['port'] ?? 443)
            || ($parts['path'] ?? '') !== '/checkout') {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        if (array_diff(array_keys($query), ['keepz_order']) !== [] || (string) ($query['keepz_order'] ?? '') !== (string) $orderId) {
            return null;
        }
        return $fallback;
    }

    public static function legacyReturnUrl(?string $url, int $orderId): ?string
    {
        if ($url === null || $url === '' || strlen($url) > 4096) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return null;
        parse_str($parts['query'] ?? '', $query);
        if (($parts['scheme'] ?? '') === 'mili-customer' && ($parts['host'] ?? '') === 'payment-return'
            && ($parts['path'] ?? '') === '/order' && (string) ($query['id'] ?? '') === (string) $orderId
            && array_diff(array_keys($query), ['id','contact_number','create_account','guest_id','status']) === []) {
            return $url;
        }
        $origin = parse_url(rtrim((string) config('checkout_payments.web_origin', config('app.url')), '/'));
        if (!is_array($origin) || ($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== strtolower($origin['host'] ?? '')
            || ($parts['port'] ?? 443) !== ($origin['port'] ?? 443)
            || !in_array($parts['path'] ?? '', ['/profile','/order','/home','/payment','/checkout'], true)
            || array_diff(array_keys($query), ['page','order_id','total','status','keepz_order']) !== []) return null;
        foreach (['order_id','keepz_order'] as $key) {
            if (isset($query[$key]) && (string) $query[$key] !== (string) $orderId) return null;
        }
        return $url;
    }
}
