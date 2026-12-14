<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\DeliveryMan\Profile\ProfileController;
use App\Http\Middleware\LocalizationMiddleware;
use App\Models\DeliveryMan;
use App\Services\DeliveryMan\DeliveryManService;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class CourierAccountDeletionLocalizationTest extends TestCase
{
    private const PATH = '/api/testing/courier-account-deletion';

    private function fakeCourier(int $ongoingOrders): void
    {
        $courier = new DeliveryMan;
        $courier->setAttribute('id', 77);
        $courier->setRelation('wallet', (object) ['collected_cash' => 25]);
        $this->actingAs($courier, 'delivery_men');

        $this->mock(DeliveryManService::class, function ($service) use ($ongoingOrders): void {
            $service->shouldReceive('ongoingOrderCount')->with(77)->andReturn($ongoingOrders);
            $service->shouldNotReceive('removeAccount');
        });

        Route::delete(self::PATH, [ProfileController::class, 'destroy'])
            ->middleware(LocalizationMiddleware::class);
    }

    public function test_cash_block_rules_and_error_code_are_unchanged_in_all_app_languages(): void
    {
        $this->fakeCourier(0);

        $messages = [
            'ka' => 'თქვენ გაქვთ შეგროვებული ნაღდი თანხა. ანგარიშის წაშლამდე დაფარეთ დავალიანება.',
            'en' => 'You have cash in hand, you have to pay the due to delete your account.',
            'ru' => 'У вас есть собранные наличные. Погасите задолженность, прежде чем удалить аккаунт.',
        ];

        foreach ($messages as $locale => $message) {
            $this->deleteJson(self::PATH, [], ['X-localization' => $locale])
                ->assertForbidden()
                ->assertJsonPath('errors.0.code', 'on-going')
                ->assertJsonPath('errors.0.message', $message);
        }
    }

    public function test_ongoing_orders_take_precedence_and_are_explained_in_georgian(): void
    {
        $this->fakeCourier(1);

        $this->deleteJson(self::PATH, [], ['X-localization' => 'ka'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'on-going')
            ->assertJsonPath('errors.0.message', 'ანგარიშის წაშლამდე დაასრულეთ მიმდინარე და მიღებული შეკვეთები.');
    }
}
