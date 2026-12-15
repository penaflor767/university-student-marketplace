<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\Listing;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $items = CartItem::query()
            ->with(['listing.category:id,name,slug', 'listing.seller:id,name'])
            ->where('user_id', $user->getKey())
            ->orderBy('id')
            ->get();

        $subtotalCents = 0;
        $data = $items->map(function (CartItem $item) use (&$subtotalCents, $user): array {
            $listing = $item->listing;
            $isAvailable = $listing->status === 'available'
                && $listing->available_quantity >= $item->quantity
                && $listing->seller_id !== $user->getKey();

            if ($isAvailable) {
                $subtotalCents += Money::toMinorUnits($listing->price) * $item->quantity;
            }

            return [
                'id' => $item->getKey(),
                'quantity' => $item->quantity,
                'available' => $isAvailable,
                'listing' => $listing,
                'line_total' => $isAvailable
                    ? Money::fromMinorUnits(Money::toMinorUnits($listing->price) * $item->quantity)
                    : null,
            ];
        });

        return response()->json([
            'data' => $data,
            'subtotal' => Money::fromMinorUnits($subtotalCents),
            'currency' => (string) config('services.xendit.currency'),
            'checkout_mode' => (string) config('services.marketplace.checkout_mode'),
            'pending_order_number' => Order::query()
                ->where('buyer_id', $user->getKey())
                ->where('status', 'pending')
                ->latest()
                ->value('order_number'),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'listing_id' => ['required', 'integer', 'exists:listings,id'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $cartItem = DB::transaction(function () use ($validated, $user): CartItem {
            $listing = Listing::query()->lockForUpdate()->findOrFail($validated['listing_id']);

            if ($listing->seller_id === $user->getKey()) {
                throw ValidationException::withMessages([
                    'listing_id' => ['You cannot add your own listing to the cart.'],
                ]);
            }

            if ($listing->status !== 'available' || $listing->available_quantity < 1) {
                throw ValidationException::withMessages([
                    'listing_id' => ['This listing is no longer available.'],
                ]);
            }

            $item = CartItem::query()
                ->where('user_id', $user->getKey())
                ->where('listing_id', $listing->getKey())
                ->lockForUpdate()
                ->first();
            $quantity = ($item?->quantity ?? 0) + ($validated['quantity'] ?? 1);

            if ($quantity > $listing->available_quantity) {
                throw ValidationException::withMessages([
                    'quantity' => ['The requested quantity exceeds current stock.'],
                ]);
            }

            if (! $item) {
                $item = new CartItem([
                    'user_id' => $user->getKey(),
                    'listing_id' => $listing->getKey(),
                ]);
            }

            $item->quantity = $quantity;
            $item->save();

            return $item;
        });

        return response()->json([
            'message' => 'Added to cart.',
            'id' => $cartItem->getKey(),
        ], 201);
    }

    public function update(Request $request, int $listing): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        DB::transaction(function () use ($listing, $validated, $user): void {
            $item = CartItem::query()
                ->where('user_id', $user->getKey())
                ->where('listing_id', $listing)
                ->lockForUpdate()
                ->firstOrFail();
            $product = Listing::query()->lockForUpdate()->findOrFail($listing);

            if (
                $product->seller_id === $user->getKey()
                || $product->status !== 'available'
                || $validated['quantity'] > $product->available_quantity
            ) {
                throw ValidationException::withMessages([
                    'quantity' => ['The requested quantity is not available.'],
                ]);
            }

            $item->update(['quantity' => $validated['quantity']]);
        });

        return response()->json(['message' => 'Cart updated.']);
    }

    public function remove(Request $request, int $listing): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        CartItem::query()
            ->where('user_id', $user->getKey())
            ->where('listing_id', $listing)
            ->delete();

        return response()->json(['message' => 'Removed from cart.']);
    }
}
