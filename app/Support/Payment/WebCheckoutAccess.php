<?php

namespace App\Support\Payment;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Order-scoped, HttpOnly proof for browser guests; numeric guest_id is not a secret. */
final class WebCheckoutAccess
{
    public static function isWeb(Request $request): bool
    {
        return $request->header('X-Mili-Checkout-Client') === 'web';
    }

    public static function owns(Request $request, Order $order): bool
    {
        if ($request->bearerToken()) {
            $user = auth('api')->user();
            if ($user !== null && !(bool) $order->is_guest
                && (string) $user->id === (string) $order->user_id) {
                return true;
            }
        }
        // The server-issued, exact-order proof survives guest -> account
        // transitions. A public numeric guest_id is never an access credential.
        try {
            $proof = json_decode(Crypt::decryptString((string) $request->cookie(self::cookieName((int) $order->id))), true, 16, JSON_THROW_ON_ERROR);
            return is_array($proof) && ($proof['order_id'] ?? null) === (int) $order->id
                && (string) ($proof['guest_id'] ?? '') === (string) $order->user_id
                && (int) ($proof['expires_at'] ?? 0) > now()->timestamp;
        } catch (Throwable) {
            return false;
        }
    }

    public static function attach(Request $request, Order $order, Response $response): Response
    {
        if (!self::isWeb($request)) {
            return $response;
        }
        $expiry = now()->addDays(7);
        $value = Crypt::encryptString(json_encode([
            'order_id' => (int) $order->id, 'guest_id' => (string) $order->user_id,
            'expires_at' => $expiry->timestamp,
        ], JSON_THROW_ON_ERROR));
        $response->headers->setCookie(Cookie::create(self::cookieName((int) $order->id))
            ->withValue($value)->withExpires($expiry)->withPath('/api/v1/customer/order-payment')
            ->withSecure($request->isSecure() || app()->environment('production'))
            ->withHttpOnly(true)->withSameSite(Cookie::SAMESITE_LAX));
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    public static function cookieName(int $orderId): string
    {
        return 'mili_checkout_'.$orderId;
    }

    /** Candidate IDs only; each order still requires owns() verification. */
    public static function candidateOrderIds(Request $request): array
    {
        $ids = [];
        foreach (array_keys($request->cookies->all()) as $name) {
            if (preg_match('/^mili_checkout_([1-9][0-9]{0,17})$/', (string) $name, $matches)) {
                $ids[] = (int) $matches[1];
            }
        }
        return array_slice($ids, 0, 50);
    }
}
