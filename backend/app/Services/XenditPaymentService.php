<?php

namespace App\Services;

use App\Exceptions\XenditPaymentException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class XenditPaymentService
{
    /**
     * @return array{payment_session_id: string, payment_link_url: string, expires_at: string|null}
     */
    public function createSession(Order $order, User $buyer): array
    {
        $customerName = preg_split('/\s+/', trim($buyer->name), 2) ?: [$buyer->name];
        $order->loadMissing('items.listing.category');

        $payload = [
            'reference_id' => $order->order_number,
            'session_type' => 'PAY',
            'mode' => 'PAYMENT_LINK',
            'amount' => (float) $order->total_amount,
            'currency' => (string) config('services.xendit.currency'),
            'country' => (string) config('services.xendit.country'),
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'reference_id' => 'orderitem'.$item->getKey(),
                'name' => $item->listing_name,
                'type' => 'PHYSICAL_PRODUCT',
                'net_unit_amount' => (float) $item->unit_price,
                'quantity' => $item->quantity,
                'category' => $item->listing->category->name,
                'currency' => $order->currency,
            ])->all(),
            'customer' => [
                'reference_id' => 'user'.$buyer->getKey().'order'.str_replace('-', '', $order->order_number),
                'type' => 'INDIVIDUAL',
                'email' => $buyer->email,
                'individual_detail' => array_filter([
                    'given_names' => $customerName[0],
                    'surname' => $customerName[1] ?? null,
                ], static fn (?string $value): bool => $value !== null && $value !== ''),
            ],
        ];

        $response = $this->send(
            fn () => Http::acceptJson()
                ->withBasicAuth($this->secretKey(), '')
                ->timeout(20)
                ->post(rtrim((string) config('services.xendit.api_url'), '/').'/sessions', $payload),
        );

        if (! $response->successful()) {
            $error = $response->json();

            Log::warning('Xendit payment session request failed.', [
                'status' => $response->status(),
                'error_code' => is_array($error) && is_string($error['error_code'] ?? null)
                    ? $error['error_code']
                    : null,
            ]);

            throw new XenditPaymentException('Xendit could not create the payment session.');
        }

        $data = $response->json();
        $sessionId = is_array($data) ? ($data['payment_session_id'] ?? null) : null;
        $paymentUrl = is_array($data) ? ($data['payment_link_url'] ?? null) : null;
        $urlScheme = is_string($paymentUrl) ? parse_url($paymentUrl, PHP_URL_SCHEME) : null;

        if (
            ! is_string($sessionId)
            || $sessionId === ''
            || ! is_string($paymentUrl)
            || filter_var($paymentUrl, FILTER_VALIDATE_URL) === false
            || $urlScheme !== 'https'
        ) {
            throw new XenditPaymentException('Xendit returned an invalid payment session.');
        }

        return [
            'payment_session_id' => $sessionId,
            'payment_link_url' => $paymentUrl,
            'expires_at' => is_string($data['expires_at'] ?? null) ? $data['expires_at'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSession(string $sessionId): array
    {
        $response = $this->send(
            fn () => Http::acceptJson()
                ->withBasicAuth($this->secretKey(), '')
                ->timeout(20)
                ->get($this->sessionUrl($sessionId)),
        );

        return $this->sessionResponse($response, 'fetch');
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelSession(string $sessionId): array
    {
        $response = $this->send(
            fn () => Http::acceptJson()
                ->withBasicAuth($this->secretKey(), '')
                ->timeout(20)
                ->post($this->sessionUrl($sessionId).'/cancel'),
        );

        return $this->sessionResponse($response, 'cancel');
    }

    private function sessionUrl(string $sessionId): string
    {
        return rtrim((string) config('services.xendit.api_url'), '/')
            .'/sessions/'.rawurlencode($sessionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionResponse(Response $response, string $operation): array
    {
        if (! $response->successful()) {
            $error = $response->json();

            Log::warning('Xendit payment session request failed.', [
                'operation' => $operation,
                'status' => $response->status(),
                'error_code' => is_array($error) && is_string($error['error_code'] ?? null)
                    ? $error['error_code']
                    : null,
            ]);

            throw new XenditPaymentException('Xendit could not verify the payment session.');
        }

        $data = $response->json();
        if (! is_array($data) || ! is_string($data['status'] ?? null)) {
            throw new XenditPaymentException('Xendit returned an invalid payment session.');
        }

        return $data;
    }

    private function secretKey(): string
    {
        $secretKey = (string) config('services.xendit.secret_key');

        if ($secretKey === '') {
            throw new XenditPaymentException('Xendit is not configured.');
        }

        return $secretKey;
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new XenditPaymentException('Xendit is temporarily unavailable.', previous: $exception);
        }
    }
}
