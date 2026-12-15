<?php

namespace App\Services;

use App\Models\CartItem;
use App\Models\Listing;
use App\Models\Order;

final class OrderInventory
{
    public function release(Order $order): void
    {
        $items = $order->items()->orderBy('listing_id')->get();

        foreach ($items as $item) {
            $listing = Listing::query()->lockForUpdate()->find($item->listing_id);

            if (! $listing) {
                continue;
            }

            $listing->available_quantity += $item->quantity;

            if ($listing->status === 'sold' && $listing->available_quantity > 0) {
                $listing->status = 'available';
            }

            $listing->save();
        }
    }

    public function clearPaidCart(Order $order): void
    {
        foreach ($order->items as $item) {
            CartItem::query()
                ->where('user_id', $order->buyer_id)
                ->where('listing_id', $item->listing_id)
                ->delete();
        }
    }

    public function restoreCart(Order $order): void
    {
        foreach ($order->items as $item) {
            CartItem::query()->firstOrCreate(
                [
                    'user_id' => $order->buyer_id,
                    'listing_id' => $item->listing_id,
                ],
                ['quantity' => $item->quantity],
            );
        }
    }
}
