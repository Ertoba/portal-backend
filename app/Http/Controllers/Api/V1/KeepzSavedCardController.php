<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\KeepzPaymentController;
use App\CentralLogics\Helpers;
use App\Models\KeepzSavedCard;
use App\Models\Order;
use App\Services\KeepzSavedCards;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class KeepzSavedCardController extends Controller
{
    public function index(Request $request, KeepzPaymentController $gateway, KeepzSavedCards $cards): JsonResponse
    {
        $scope = $gateway->savedCardScope();
        $customer = (int) $request->user('api')->id;
        $input = $request->validate(['order_id' => 'nullable|integer|min:1']);
        $total = [];
        if ($scope !== null && isset($input['order_id'])) {
            $order = Order::withoutGlobalScopes()->where('user_id', $customer)->where('is_guest', false)->find($input['order_id']);
            abort_unless($order, 404);
            $total = [
                'amount' => round((float) $order->order_amount - (float) $order->partially_paid_amount, 2),
                'currency' => strtoupper((string) (Helpers::get_business_settings('currency', false) ?: 'GEL')),
            ];
        }
        $saved = $scope === null ? [] : $cards->active($customer, $scope)->latest()->get()
            ->map(static fn (KeepzSavedCard $card): array => [
                'id' => $card->id,
                'last_four' => $card->last_four,
                'brand' => $card->brand,
                'expires' => $card->expires_at?->format('m/y'),
            ]);

        return response()->json(['enabled' => $scope !== null, 'cards' => $saved] + $total)
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, string $card, KeepzSavedCards $cards): Response
    {
        $cards->forget((int) $request->user('api')->id, $card);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
