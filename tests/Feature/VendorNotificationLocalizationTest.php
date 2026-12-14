<?php

namespace Tests\Feature;

use App\Http\Resources\Common\System\VendorNotificationResource;
use App\Models\Notification;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use Tests\TestCase;

class VendorNotificationLocalizationTest extends TestCase
{
    public function test_saved_vendor_system_copy_follows_georgian_without_persisting_changes(): void
    {
        app()->setLocale('ka');
        $payload = [
            'type' => 'order_status',
            'title' => 'Order notification',
            'description' => '#100062: Order is picked up!',
            'order_id' => 100062,
        ];
        $model = new UserNotification(['data' => json_encode($payload)]);
        $request = Request::create('/');
        $row = (new VendorNotificationResource($model))->toArray($request);
        $this->assertSame('შეკვეთის შეტყობინება', $row['data']['title']);
        $this->assertSame('#100062 · შეკვეთა აღებულია', $row['data']['description']);
        $this->assertSame(100062, $row['data']['order_id']);
        $this->assertSame($payload, $model->data);

        app()->setLocale('en');
        $this->assertSame($payload, (new VendorNotificationResource($model))->toArray($request)['data']);
    }

    public function test_vendor_general_broadcast_copy_is_preserved(): void
    {
        app()->setLocale('ka');
        $model = new Notification();
        $model->forceFill(['title' => 'Order notification', 'description' => 'Custom copy']);
        $model->append('data');
        $row = (new VendorNotificationResource($model))->toArray(Request::create('/'));
        $this->assertSame('Order notification', $row['data']['title']);
    }
}
