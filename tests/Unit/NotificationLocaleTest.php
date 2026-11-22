<?php

namespace Tests\Unit;

use App\Models\NotificationMessage;
use App\Models\Translation;
use App\Services\System\NotificationMessageService;
use App\Support\Notification\NotificationLocale;
use App\Support\Notification\NotificationMessages;
use App\Support\Notification\NotificationText;
use App\Support\Notification\SendNotification;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** No application bootstrap, database, queues, HTTP calls, or real push delivery. */
final class NotificationLocaleTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
        ]));
        $translator = new Translator(new FileLoader(new Filesystem, dirname(__DIR__, 2).'/resources/lang'), 'en');
        $translator->setFallback('en');
        $this->app->instance('translator', $translator);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
        parent::tearDown();
    }

    public function test_otp_uses_customer_not_sender_locale_and_preserves_leading_zero_code(): void
    {
        $order = $this->order('ka');
        $payload = NotificationMessages::orderReadyOtp($order);
        $this->assertSame('შეკვეთა მზად არის ჩასაბარებლად', $payload['title']);
        $this->assertStringContainsString('კოდი: 0127', $payload['description']);
        $this->assertStringContainsString('შეკვეთის ნომერი: 24601', $payload['description']);
        $this->assertSame('0127', $order->otp);
        $this->assertSame('otp', $payload['type']);
        $this->assertSame(24601, $payload['order_id']);
        $this->assertSame('en', $this->app->getLocale(), 'Rendering must not mutate the global/sender locale.');

        $english = NotificationMessages::orderReadyOtp($this->order('en'));
        $this->assertSame('Order ready to be delivered', $english['title']);
        $this->assertStringContainsString('OTP: 0127', $english['description']);
    }

    #[DataProvider('supportedLocales')]
    public function test_every_existing_locale_has_real_title_and_body_catalog(string $locale): void
    {
        $payload = NotificationLocale::render(NotificationMessages::orderReadyOtp($this->order($locale)), $locale);
        $this->assertStringNotContainsString('notifications.', $payload['title']);
        $this->assertStringNotContainsString('notifications.', $payload['description']);
        $this->assertStringNotContainsString(':otp', $payload['description']);
        $this->assertStringContainsString('0127', $payload['description']);
        $this->assertArrayNotHasKey(NotificationLocale::SPEC, $payload);
        if ($locale !== 'en') {
            $this->assertNotSame('Order ready to be delivered', $payload['title']);
        }
    }

    public static function supportedLocales(): array
    {
        return [['en'], ['ka'], ['ru'], ['ar'], ['bn']];
    }

    #[DataProvider('localeAliases')]
    public function test_locale_aliases_and_invalid_values_have_safe_fallback(mixed $input, string $expected): void
    {
        $this->assertSame($expected, NotificationLocale::normalize($input));
    }

    public static function localeAliases(): array
    {
        return [['ka-GE', 'ka'], [' KA_ge ', 'ka'], ['ru-RU', 'ru'], ['en_US', 'en'], [null, 'en'], ['', 'en'], ['../../ka', 'en'], ['unknown', 'en'], [[], 'en']];
    }

    public function test_repeated_recipient_rendering_does_not_reuse_other_customers_locale(): void
    {
        $source = NotificationMessages::fundAddedToWallet();
        $georgian = NotificationLocale::render($source, 'ka');
        $english = NotificationLocale::render($source, 'en');
        $russian = NotificationLocale::render($source, 'ru');
        $this->assertSame('თანხა ჩაირიცხა', $georgian['title']);
        $this->assertSame('თქვენს საფულეს თანხა დაემატა.', $georgian['description']);
        $this->assertSame('Fund added', $english['title']);
        $this->assertSame('Средства зачислены', $russian['title']);
        $this->assertSame('add_fund', $georgian['type']);
    }

    public function test_referral_and_loyalty_values_are_substituted_without_altering_user_text(): void
    {
        $name = 'Nino :amount <tag>';
        $payload = NotificationLocale::render(NotificationMessages::referralCodeUsed($name, ''), 'ka');
        $this->assertStringContainsString($name, $payload['title']);
        $loyalty = NotificationLocale::render(NotificationMessages::loyaltyPointsEarned('125.50'), 'ka');
        $this->assertStringContainsString('125.50', $loyalty['description']);
        $this->assertSame('loyalty_point', $loyalty['type']);
    }

    public function test_custom_chat_and_admin_broadcast_text_is_never_machine_translated(): void
    {
        $payload = NotificationMessages::make('Custom English title', 'User authored body: 0127', ['type' => 'message']);
        $this->assertSame($payload, NotificationLocale::render($payload, 'ka'));
    }

    public function test_database_translation_wins_and_placeholders_remain_supported(): void
    {
        $row = $this->template();
        $row->setRelation('translations', new Collection([
            new Translation(['locale' => 'en', 'key' => $row->key, 'value' => 'Wrong locale']),
            new Translation(['locale' => 'ka', 'key' => $row->key, 'value' => 'გამარჯობა {userName}, შეკვეთა {orderId}, მაღაზია {storeName}, კურიერი {deliveryManName}']),
        ]));
        $message = (new NotificationMessageService)->localizedStatusMessage($row, 'ka-GE');
        $formatted = NotificationText::format($message, user_name: 'Nino', store_name: 'MILI', delivery_man_name: 'Gio', order_id: '24601');
        $this->assertSame('გამარჯობა Nino, შეკვეთა 24601, მაღაზია MILI, კურიერი Gio', $formatted);
    }

    public function test_missing_or_blank_georgian_database_translation_uses_georgian_status_fallback(): void
    {
        $row = $this->template();
        $row->setRelation('translations', new Collection([
            new Translation(['locale' => 'ka', 'key' => $row->key, 'value' => '  ']),
        ]));
        $message = (new NotificationMessageService)->localizedStatusMessage($row, 'ka');
        $this->assertSame('თქვენი შეკვეთა #24601 მზადდება.', NotificationText::format($message, order_id: 24601));
    }

    public function test_disabled_template_remains_disabled_and_english_custom_copy_is_preserved(): void
    {
        $service = new NotificationMessageService;
        $row = $this->template();
        $this->assertSame('Custom {orderId} English template', $service->localizedStatusMessage($row, 'en'));
        $row->status = 0;
        $this->assertSame(0, $service->localizedStatusMessage($row, 'ka'));
    }

    public function test_english_copy_in_a_non_english_translation_row_is_not_used_as_a_translation(): void
    {
        $row = $this->template();
        $row->setRelation('translations', new Collection([
            new Translation(['locale' => 'ka', 'key' => $row->key, 'value' => $row->getRawOriginal('message')]),
        ]));
        $message = (new NotificationMessageService)->localizedStatusMessage($row, 'ka');
        $this->assertSame('თქვენი შეკვეთა #24601 მზადდება.', NotificationText::format($message, order_id: 24601));
    }

    public function test_scheduled_message_fallback_uses_recipient_locale_and_preserves_name_placeholder(): void
    {
        $row = $this->template();
        $row->key = 'monthly_order_reminder';
        $text = (new NotificationMessageService)->localizedTemplate($row, 'ka', 'monthly_body');
        $this->assertSame('Nino, თქვენი ყოველთვიური საჭიროებების ხელახლა შეკვეთის დროა.', NotificationText::format($text, user_name: 'Nino'));
        $this->assertSame('en', $this->app->getLocale());
    }

    public function test_no_recipient_lookup_occurs_for_non_system_messages_or_unusable_tokens(): void
    {
        $plain = ['title' => 'Custom title', 'description' => 'Custom text'];
        $this->assertSame($plain, NotificationLocale::forCustomer(42, $plain));
        $this->assertSame($plain, NotificationLocale::forCustomerToken('token', $plain));
        foreach ([null, '', '@', '-', 'null', 'undefined'] as $token) {
            $result = NotificationLocale::forCustomerToken($token, NotificationMessages::fundAddedToWallet());
            $this->assertArrayNotHasKey(NotificationLocale::SPEC, $result);
        }
    }

    public function test_language_lookups_do_not_hydrate_users_or_trigger_subscription_observers(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/app/Support/Notification/NotificationLocale.php');
        $this->assertSame(2, substr_count($source, "->toBase()->value('current_language_key')"));
    }

    public function test_system_catalog_keys_and_placeholders_match_across_all_existing_languages(): void
    {
        $english = require dirname(__DIR__, 2).'/resources/lang/en/notifications.php';
        foreach (['ka', 'ru', 'ar', 'bn'] as $locale) {
            $catalog = require dirname(__DIR__, 2).'/resources/lang/'.$locale.'/notifications.php';
            $this->assertSame(array_keys($english), array_keys($catalog), $locale);
            foreach ($english as $key => $value) {
                if (is_array($value)) {
                    $this->assertSame(array_keys($value), array_keys($catalog[$key]), $locale.'.'.$key);
                    foreach ($value as $status => $text) {
                        $this->assertPlaceholdersMatch($text, $catalog[$key][$status], $locale.'.'.$key.'.'.$status);
                    }
                } else {
                    $this->assertPlaceholdersMatch($value, $catalog[$key], $locale.'.'.$key);
                }
            }
        }
    }

    public function test_fcm_background_alert_and_foreground_data_have_identical_localized_text(): void
    {
        $data = NotificationLocale::render(NotificationMessages::orderReadyOtp($this->order('ka')), 'ka');
        $method = new \ReflectionMethod(SendNotification::class, 'deviceMessage');
        $message = $method->invoke(null, 'not-a-real-token', $data, null)->toArray()['message'];
        $this->assertSame($data['title'], $message['notification']['title']);
        $this->assertSame($data['description'], $message['notification']['body']);
        $this->assertSame($message['notification']['title'], $message['data']['title']);
        $this->assertSame($message['notification']['body'], $message['data']['body']);
        $this->assertArrayNotHasKey(NotificationLocale::SPEC, $message['data']);
    }

    private function order(string $locale): object
    {
        return (object) ['id' => 24601, 'otp' => '0127', 'is_guest' => false, 'customer' => (object) ['current_language_key' => $locale]];
    }

    private function template(): NotificationMessage
    {
        $row = new NotificationMessage;
        $row->setRawAttributes(['key' => 'order_processing_message', 'status' => 1, 'message' => 'Custom {orderId} English template'], true);
        $row->setRelation('translations', new Collection);
        return $row;
    }

    private function assertPlaceholdersMatch(string $english, string $translated, string $context): void
    {
        preg_match_all('/:[a-z_]+/', $english, $expected);
        preg_match_all('/:[a-z_]+/', $translated, $actual);
        sort($expected[0]);
        sort($actual[0]);
        $this->assertSame($expected[0], $actual[0], $context);
    }
}
