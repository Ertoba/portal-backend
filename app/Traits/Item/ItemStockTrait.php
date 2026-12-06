<?php

namespace App\Traits\Item;

use App\Services\Marketing\FlashSaleItemService;
use App\Models\FlashSaleItem;
use App\Models\Item;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

trait ItemStockTrait
{
    /**
     * Reserve all lines against fresh, deterministically locked rows. In
     * particular, two variants of one SKU must not save two stale item clones.
     * The caller's order transaction owns these locks, never the payment UI.
     */
    public static function reserveItemStockAtomically(array $lines, bool $restore = false, bool $updateFlash = true): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Stock reservation requires an order transaction.');
        }

        $groups = [];
        foreach ($lines as $line) {
            $model = $line['item'] ?? null;
            $quantity = $line['quantity'] ?? 0;
            if (!$model instanceof Model || !is_numeric($quantity)
                || (float) $quantity !== (float) (int) $quantity || (int) $quantity < 1) {
                throw ValidationException::withMessages(['stock' => translate('messages.Is out of stock')]);
            }
            $key = $model->getTable().'|'.$model->getKey();
            $groups[$key] ??= ['model' => $model, 'quantity' => 0, 'variants' => []];
            $groups[$key]['quantity'] += (int) $quantity;
            $variant = $line['variant'] ?? null;
            if ($variant !== null && $variant !== '') {
                $groups[$key]['variants'][(string) $variant] =
                    ($groups[$key]['variants'][(string) $variant] ?? 0) + (int) $quantity;
            }
        }
        ksort($groups, SORT_STRING);

        foreach ($groups as $group) {
            $prototype = $group['model'];
            $item = $prototype->newQueryWithoutRelationships()->withoutGlobalScopes()
                ->whereKey($prototype->getKey())->lockForUpdate()->first();
            if (!$item) {
                throw ValidationException::withMessages(['stock' => translate('messages.Is out of stock')]);
            }
            $variants = is_array($item->variations) ? $item->variations : (json_decode($item->variations ?? '[]', true) ?: []);
            if (!$restore && (int) $item->stock < $group['quantity']) {
                throw ValidationException::withMessages(['stock' => translate('messages.Is out of stock')]);
            }
            foreach ($group['variants'] as $type => $quantity) {
                $index = collect($variants)->search(fn ($value) => (string) ($value['type'] ?? '') === (string) $type);
                if ($index === false || (!$restore && (int) ($variants[$index]['stock'] ?? 0) < $quantity)) {
                    throw ValidationException::withMessages(['stock' => translate('messages.Is out of stock')]);
                }
                $variants[$index]['stock'] = (int) $variants[$index]['stock'] + ($restore ? $quantity : -$quantity);
            }
            $item->stock = (int) $item->stock + ($restore ? $group['quantity'] : -$group['quantity']);
            if ($group['variants']) {
                $item->variations = json_encode($variants);
            }
            $item->saveOrFail();
            if ($updateFlash && $item instanceof Item) {
                self::updateFlashSaleStock($item, $group['quantity'], $restore)?->saveOrFail();
            }
        }
    }

    public static function updateItemStock($item, $quantity, $variant = null)
    {
        if (isset($variant)) {
            $variations = is_array($item['variations']) ? $item['variations'] : json_decode($item['variations'], true);

            foreach ($variations as $key => $value) {
                if ($value['type'] == $variant) {
                    $variations[$key]['stock'] -= $quantity;
                }
            }
            $item['variations'] = json_encode($variations);
        }
        $item->stock -= $quantity;

        return $item;
    }

    public static function updateFlashSaleStock($item, $quantity, $decreaseStock = false)
    {
        $flashSaleItem = app(FlashSaleItemService::class)->findActiveRunningForItem($item->id);

        if ($flashSaleItem) {
            $flashSaleItem = FlashSaleItem::withoutGlobalScopes()->whereKey($flashSaleItem->getKey())
                ->lockForUpdate()->first();
        }
        if ($flashSaleItem) {
            $flashSaleItem->sold = $decreaseStock
                ? max(0, $flashSaleItem->sold - $quantity)
                : $flashSaleItem->sold + $quantity;

            $flashSaleItem->available_stock = max(0, $flashSaleItem->stock - $flashSaleItem->sold);
        }

        return $flashSaleItem;
    }
}
