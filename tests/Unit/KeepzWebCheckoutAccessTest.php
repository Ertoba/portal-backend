<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Support\Payment\KeepzWebUrls;
use App\Support\Payment\PaymentReturnUrl;
use App\Support\Payment\WebCheckoutAccess;
use Illuminate\Http\Request;
use Tests\TestCase;

final class KeepzWebCheckoutAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'checkout_payments.web_origin' => 'https://mili.ge',
            'checkout_payments.keepz_checkout_hosts' => ['app.keepz.me']]);
        $this->app->forgetInstance('encrypter');
    }

    private function order(int $id = 1001, int $owner = 11): Order
    {
        return (new Order())->forceFill(['id' => $id, 'user_id' => $owner, 'is_guest' => 1]);
    }

    private function proof(): string
    {
        $request = Request::create('https://mili.ge/api/v1/customer/order/place', 'POST', ['guest_id' => 11]);
        $request->headers->set('X-Mili-Checkout-Client', 'web');
        $response = WebCheckoutAccess::attach($request, $this->order(), response()->json(['order_id' => 1001]));
        $cookie = $response->headers->getCookies()[0];
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('/api/v1/customer/order-payment', $cookie->getPath());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        return $cookie->getValue();
    }

    public function test_numeric_guest_id_alone_cannot_authorize_web_payment(): void
    {
        $this->assertFalse(WebCheckoutAccess::owns(Request::create('/', 'POST', ['guest_id' => 11]), $this->order()));
    }

    public function test_order_scoped_guest_proof_survives_request_without_exposing_it_to_js(): void
    {
        $request = Request::create('/', 'POST', ['guest_id' => 11], [WebCheckoutAccess::cookieName(1001) => $this->proof()]);
        $this->assertTrue(WebCheckoutAccess::owns($request, $this->order()));
        $this->assertFalse(WebCheckoutAccess::owns($request, $this->order(1002)));
        $this->assertFalse(WebCheckoutAccess::owns($request, $this->order(1001, 12)));
    }

    public function test_tampered_cookie_is_rejected(): void
    {
        $request = Request::create('/', 'POST', ['guest_id' => 11], [WebCheckoutAccess::cookieName(1001) => $this->proof().'x']);
        $this->assertFalse(WebCheckoutAccess::owns($request, $this->order()));
    }

    public function test_proof_survives_guest_identity_rotation_but_not_owner_change(): void
    {
        $request = Request::create('/', 'POST', ['guest_id' => 999], [WebCheckoutAccess::cookieName(1001) => $this->proof()]);
        $this->assertTrue(WebCheckoutAccess::owns($request, $this->order()));
        $this->assertFalse(WebCheckoutAccess::owns($request, $this->order(1001, 999)));
    }

    public function test_server_attached_new_account_proof_does_not_require_a_public_guest_id(): void
    {
        $order = $this->order()->forceFill(['is_guest' => 0]);
        $request = Request::create('https://mili.ge/api/v1/customer/order/place', 'POST');
        $request->headers->set('X-Mili-Checkout-Client', 'web');
        $response = WebCheckoutAccess::attach($request, $order, response()->json(['order_id' => 1001]));
        $cookie = $response->headers->getCookies()[0];
        $resume = Request::create('/', 'POST', [], [$cookie->getName() => $cookie->getValue()]);
        $this->assertTrue(WebCheckoutAccess::owns($resume, $order));
        $this->assertFalse(WebCheckoutAccess::owns(Request::create('/', 'POST', ['user_id' => 11]), $order));
    }

    public function test_checkout_host_has_exact_https_origin_allowlist(): void
    {
        $this->assertTrue(KeepzWebUrls::checkout('https://app.keepz.me/pay?attempt=fixture'));
        foreach (['http://app.keepz.me/pay','//app.keepz.me/pay','https://app.keepz.me.evil.test/pay','https://evil.test@app.keepz.me/pay','https://app.keepz.me:444/pay','javascript:alert(1)'] as $url) {
            $this->assertFalse(KeepzWebUrls::checkout($url), $url);
        }
    }

    public function test_return_url_binds_origin_path_and_order_without_nested_redirect(): void
    {
        $this->assertSame('https://mili.ge/checkout?keepz_order=1001', KeepzWebUrls::returnUrl(null, 1001));
        foreach (['https://evil.test/checkout?keepz_order=1001','//mili.ge/checkout?keepz_order=1001','https://mili.ge/checkout?keepz_order=1002','https://mili.ge/checkout?keepz_order=1001&next=https://evil.test','https://mili.ge/profile?keepz_order=1001','https://mili.ge/checkout?keepz_order=1001#success'] as $url) {
            $this->assertNull(KeepzWebUrls::returnUrl($url, 1001), $url);
        }
    }

    public function test_payment_result_preserves_web_and_mobile_return_references(): void
    {
        foreach ([
            'https://mili.ge/checkout?keepz_order=1001' => ['keepz_order' => '1001'],
            'mili-customer://payment-return/order?id=1001&create_account=false' => ['id' => '1001', 'create_account' => 'false'],
            'https://mili.ge/payment#receipt' => [],
        ] as $return => $reference) {
            $redirect = PaymentReturnUrl::withResult($return, 'success', 'a+b/c=');
            parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
            $this->assertSame($reference + ['flag' => 'success', 'token' => 'a+b/c='], $query);
            $this->assertSame(parse_url($return, PHP_URL_FRAGMENT), parse_url($redirect, PHP_URL_FRAGMENT));
        }
    }

    public function test_mobile_return_scheme_keeps_legacy_shape_but_rejects_foreign_order(): void
    {
        $url = 'mili-customer://payment-return/order?id=1001&guest_id=11&create_account=false';
        $this->assertSame($url, KeepzWebUrls::legacyReturnUrl($url, 1001));
        $this->assertNull(KeepzWebUrls::legacyReturnUrl($url, 1002));
        $this->assertNull(KeepzWebUrls::legacyReturnUrl('mili-customer://evil/order?id=1001', 1001));
    }
}
