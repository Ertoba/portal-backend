<?php

namespace App\Support\Payment;

/** Append the existing payment return hints without corrupting the order reference. */
final class PaymentReturnUrl
{
    public static function withResult(string $url, string $flag, string $token): string
    {
        [$target, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $separator = !str_contains($target, '?') ? '?' : (str_ends_with($target, '?') || str_ends_with($target, '&') ? '' : '&');
        $query = http_build_query(['flag' => $flag, 'token' => $token], '', '&', PHP_QUERY_RFC3986);

        return $target.$separator.$query.($fragment === null ? '' : '#'.$fragment);
    }
}
