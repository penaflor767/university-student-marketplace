<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderInventory;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class XenditWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        OrderInventory $inventory,
    ): JsonResponse {
        $callbackToken = (string) config('services.xendit.callback_token');
        $providedToken = (string) $request->header('x-callback-token');

        if ($callbackToken === '') {
            return response()->json(['message' => 'Xendit webhook is not configured.'], 503);
        }

        if ($providedToken === '' || ! hash_equals($callbackToken, $providedToken)) {
            return response()->json(['message' => 'Invalid callback token.'], 401);
        }

        $event = $request->input('event');

        if (! in_array($event, ['payment_session.completed', 'payment_session.expired'], true)) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $data = $request->input('data');

        if (! is_array($data)) {
            return response()->json(['message' => 'Payment session data is required.'], 422);
        }

        $sessionId = $data['payment_session_id'] ?? $request->input('payment_session_id');

        if (! is_string($sessionId) || $sessionId === '') {
            return response()->json(['message' => 'Payment session ID is required.'], 422);
        }

        $order = Order::query()
            ->where('xendit_payment_session_id', $sessionId)
            ->first();

        if (! $order) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $amountMatches = true;
        if (array_key_exists('amount', $data) && is_numeric($data['amount'])) {
            try {
                $amountMatches = Money::toMinorUnits($data['amount'])
                    === Money::toMinorUnits($order->total_amount);
            } catch (InvalidArgumentException) {
                $amountMatches = false;
            }
        } elseif (array_key_exists('amount', $data)) {
            $amountMatches = false;
        }

        if (
            (isset($data['payment_session_id']) && $data['payment_session_id'] !== $sessionId)
            || (isset($data['reference_id']) && $data['reference_id'] !== $order->order_number)
            || ! $amountMatches
            || (isset($data['currency']) && strtoupper((string) $data['currency']) !== $order->currency)
            || (isset($data['session_type']) && $data['session_type'] !== 'PAY')
        ) {
            Log::warning('Xendit payment session did not match its marketplace order.', [
                'order_id' => $order->getKey(),
                'session_id' => $sessionId,
            ]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        if (
            $event === 'payment_session.expired'
            && isset($data['status'])
            && $data['status'] !== 'EXPIRED'
        ) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        DB::transaction(function () use ($order, $event, $inventory): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($lockedOrder->status !== 'pending') {
                if ($event === 'payment_session.completed' && in_array($lockedOrder->status, ['cancelled', 'expired'], true)) {
                    Log::warning('Xendit reported payment for an order whose inventory was released.', [
                        'order_id' => $lockedOrder->getKey(),
                        'session_id' => $lockedOrder->xendit_payment_session_id,
                    ]);
                    $lockedOrder->update(['status' => 'paid']);
                    $inventory->clearPaidCart($lockedOrder->load('items'));
                }

                return;
            }

            if ($event === 'payment_session.completed') {
                $lockedOrder->update(['status' => 'paid']);
                $inventory->clearPaidCart($lockedOrder->load('items'));

                return;
            }

            $lockedOrder->update(['status' => 'expired']);
            $inventory->release($lockedOrder);
            $inventory->restoreCart($lockedOrder->load('items'));
        });

        return response()->json(['received' => true]);
    }
}
