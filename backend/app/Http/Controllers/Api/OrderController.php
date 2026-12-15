<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\XenditPaymentException;
use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\Listing;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderInventory;
use App\Services\XenditPaymentService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => Order::query()
                ->with('items:id,order_id,listing_id,listing_name,unit_price,quantity')
                ->where('buyer_id', $user->getKey())
                ->latest()
                ->limit(50)
                ->get(),
        ]);
    }

    public function show(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::query()
            ->with('items:id,order_id,listing_id,listing_name,unit_price,quantity')
            ->where('buyer_id', $request->user()->getKey())
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json(['data' => $this->orderData($order)]);
    }

    public function cancel(
        Request $request,
        string $orderNumber,
        XenditPaymentService $xendit,
        OrderInventory $inventory,
    ): JsonResponse {
        $order = Order::query()
            ->with('items')
            ->where('buyer_id', $request->user()->getKey())
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        if ($order->status !== 'pending') {
            return response()->json(['data' => $this->orderData($order)]);
        }

        $sessionId = $order->xendit_payment_session_id;
        if (! is_string($sessionId) || $sessionId === '') {
            return response()->json(['message' => 'This order has no active Xendit session.'], 409);
        }

        try {
            $session = $xendit->getSession($sessionId);
            $this->assertSessionMatchesOrder($session, $order);

            if (strtoupper($session['status']) === 'ACTIVE') {
                $xendit->cancelSession($sessionId);
                $session = $xendit->getSession($sessionId);
                $this->assertSessionMatchesOrder($session, $order);
            }
        } catch (XenditPaymentException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Xendit could not verify or cancel this checkout. Your order and cart are unchanged; try again.',
            ], 502);
        }

        $providerStatus = strtoupper($session['status']);
        $this->applyProviderStatus($order, $providerStatus, $inventory);

        $order->refresh()->load('items');

        return response()->json(['data' => $this->orderData($order)]);
    }

    public function synchronize(
        Request $request,
        string $orderNumber,
        XenditPaymentService $xendit,
        OrderInventory $inventory,
    ): JsonResponse {
        $order = Order::query()
            ->with('items')
            ->where('buyer_id', $request->user()->getKey())
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        if ($order->status !== 'pending') {
            return response()->json(['data' => $this->orderData($order)]);
        }

        $sessionId = $order->xendit_payment_session_id;
        if (! is_string($sessionId) || $sessionId === '') {
            return response()->json(['message' => 'This order has no Xendit session to verify.'], 409);
        }

        try {
            $session = $xendit->getSession($sessionId);
            $this->assertSessionMatchesOrder($session, $order);
        } catch (XenditPaymentException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Xendit could not verify this order right now. Please try again.',
            ], 502);
        }

        $this->applyProviderStatus($order, strtoupper($session['status']), $inventory);
        $order->refresh()->load('items');

        return response()->json(['data' => $this->orderData($order)]);
    }

    public function store(Request $request, XenditPaymentService $xendit): JsonResponse
    {
        $buyer = $request->user();
        abort_unless($buyer instanceof User, 401);

        $checkoutMode = (string) config('services.marketplace.checkout_mode');
        if (! in_array($checkoutMode, ['demo', 'xendit'], true)) {
            throw new \LogicException('The marketplace checkout mode is invalid.');
        }

        $paymentMethodRules = [
            'string',
            Rule::in(array_keys((array) config('services.marketplace.demo_payment_methods'))),
        ];
        $validated = $request->validate([
            'payment_method' => $checkoutMode === 'demo'
                ? ['required', ...$paymentMethodRules]
                : ['sometimes', 'nullable', ...$paymentMethodRules],
        ]);

        $pendingOrder = Order::query()
            ->where('buyer_id', $buyer->getKey())
            ->where('status', 'pending')
            ->latest()
            ->first();

        if ($pendingOrder) {
            return response()->json([
                'message' => 'You already have an unpaid order. Finish or cancel that checkout before starting another.',
                'data' => ['order_number' => $pendingOrder->order_number],
            ], 409);
        }

        $order = DB::transaction(function () use ($buyer): Order {
            User::query()->lockForUpdate()->findOrFail($buyer->getKey());

            if (Order::query()->where('buyer_id', $buyer->getKey())->where('status', 'pending')->exists()) {
                abort(409, 'You already have an unpaid order. Finish or cancel that checkout before starting another.');
            }

            $cartItems = CartItem::query()
                ->where('user_id', $buyer->getKey())
                ->orderBy('listing_id')
                ->lockForUpdate()
                ->get();

            if ($cartItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => ['Your cart is empty.'],
                ]);
            }

            $snapshots = [];
            $totalCents = 0;

            foreach ($cartItems as $cartItem) {
                $listing = Listing::query()->lockForUpdate()->find($cartItem->listing_id);

                if (
                    ! $listing
                    || $listing->seller_id === $buyer->getKey()
                    || $listing->status !== 'available'
                    || $listing->available_quantity < $cartItem->quantity
                ) {
                    throw ValidationException::withMessages([
                        'cart' => ['One or more items are no longer available in the requested quantity.'],
                    ]);
                }

                $unitCents = Money::toMinorUnits($listing->price);
                $totalCents += $unitCents * $cartItem->quantity;
                $snapshots[] = [
                    'listing' => $listing,
                    'quantity' => $cartItem->quantity,
                ];
            }

            $order = Order::query()->create([
                'order_number' => (string) Str::uuid(),
                'buyer_id' => $buyer->getKey(),
                'status' => 'pending',
                'currency' => strtoupper((string) config('services.xendit.currency')),
                'total_amount' => Money::fromMinorUnits($totalCents),
            ]);

            foreach ($snapshots as $snapshot) {
                $order->items()->create([
                    'listing_id' => $snapshot['listing']->getKey(),
                    'listing_name' => $snapshot['listing']->name,
                    'unit_price' => $snapshot['listing']->price,
                    'quantity' => $snapshot['quantity'],
                ]);
            }

            return $order->load('items');
        });

        $session = null;
        if ($checkoutMode === 'xendit') {
            try {
                $session = $xendit->createSession($order, $buyer);
            } catch (XenditPaymentException $exception) {
                $order->update(['status' => 'failed']);

                report($exception);

                return response()->json([
                    'message' => $exception->getMessage().' Your cart is unchanged; please try again.',
                ], 502);
            }
        }

        $paymentMethod = $validated['payment_method'] ?? null;
        $reserved = DB::transaction(function () use ($buyer, $order, $session, $checkoutMode, $paymentMethod): bool {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($lockedOrder->status !== 'pending') {
                return false;
            }

            $items = $lockedOrder->items()->orderBy('listing_id')->get();
            $listings = [];

            foreach ($items as $item) {
                $listing = Listing::query()->lockForUpdate()->find($item->listing_id);

                if (
                    ! $listing
                    || $listing->seller_id === $buyer->getKey()
                    || $listing->status !== 'available'
                    || $listing->available_quantity < $item->quantity
                    || Money::toMinorUnits($listing->price) !== Money::toMinorUnits($item->unit_price)
                ) {
                    $lockedOrder->update(['status' => 'failed']);

                    return false;
                }

                $listings[] = [$listing, $item->quantity];
            }

            foreach ($listings as [$listing, $quantity]) {
                $listing->available_quantity -= $quantity;

                if ($listing->available_quantity === 0) {
                    $listing->status = 'sold';
                }

                $listing->save();
            }

            $lockedOrder->update([
                'status' => $checkoutMode === 'demo' ? 'simulated' : 'pending',
                'payment_method' => $checkoutMode === 'demo' ? $paymentMethod : null,
                'xendit_payment_session_id' => $session['payment_session_id'] ?? null,
                'checkout_url' => $session['payment_link_url'] ?? null,
                'expires_at' => $session['expires_at'] ?? null,
            ]);

            if ($checkoutMode === 'demo') {
                foreach ($items as $item) {
                    CartItem::query()
                        ->where('user_id', $buyer->getKey())
                        ->where('listing_id', $item->listing_id)
                        ->where('quantity', $item->quantity)
                        ->delete();
                }
            }

            return true;
        });

        if (! $reserved) {
            return response()->json([
                'message' => 'Inventory changed while checkout was starting. Review your cart and try again.',
            ], 409);
        }

        $order->refresh();

        return response()->json([
            'message' => $checkoutMode === 'demo'
                ? 'Demo checkout completed. No payment was collected.'
                : 'Payment session created.',
            'data' => [
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_mode' => $checkoutMode,
                'payment_method' => $order->payment_method,
                'total_amount' => $order->total_amount,
                'currency' => $order->currency,
                'checkout_url' => $order->checkout_url,
            ],
        ], 201);
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function assertSessionMatchesOrder(array $session, Order $order): void
    {
        $amountMatches = isset($session['amount']) && is_numeric($session['amount']);
        if ($amountMatches) {
            try {
                $amountMatches = Money::toMinorUnits($session['amount'])
                    === Money::toMinorUnits($order->total_amount);
            } catch (\InvalidArgumentException) {
                $amountMatches = false;
            }
        }

        if (
            ($session['payment_session_id'] ?? null) !== $order->xendit_payment_session_id
            || ($session['reference_id'] ?? null) !== $order->order_number
            || ! $amountMatches
            || strtoupper((string) ($session['currency'] ?? '')) !== $order->currency
            || ($session['session_type'] ?? null) !== 'PAY'
        ) {
            throw new XenditPaymentException('Xendit returned a session that did not match this order.');
        }
    }

    private function applyProviderStatus(
        Order $order,
        string $providerStatus,
        OrderInventory $inventory,
    ): void {
        DB::transaction(function () use ($order, $providerStatus, $inventory): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($lockedOrder->status !== 'pending') {
                return;
            }

            if ($providerStatus === 'COMPLETED') {
                $lockedOrder->update(['status' => 'paid']);
                $inventory->clearPaidCart($lockedOrder->load('items'));

                return;
            }

            if (in_array($providerStatus, ['CANCELED', 'CANCELLED', 'EXPIRED'], true)) {
                $lockedOrder->update([
                    'status' => $providerStatus === 'EXPIRED' ? 'expired' : 'cancelled',
                ]);
                $inventory->release($lockedOrder);
                $inventory->restoreCart($lockedOrder->load('items'));
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function orderData(Order $order): array
    {
        $order->loadMissing('items:id,order_id,listing_id,listing_name,unit_price,quantity');

        return [
            ...$order->toArray(),
            'checkout_url' => $order->status === 'pending' ? $order->checkout_url : null,
        ];
    }
}
