<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class TurnstileVerifier
{
    public const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function verify(string $token, ?string $remoteIp = null): bool
    {
        $secret = config('services.turnstile.secret_key');

        if (! is_string($secret) || trim($secret) === '') {
            return false;
        }

        $payload = [
            'secret' => $secret,
            'response' => $token,
        ];

        if (is_string($remoteIp) && $remoteIp !== '') {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $request = Http::asForm()
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(5);
            $caBundle = config('services.turnstile.ca_bundle');

            if (is_string($caBundle) && $caBundle !== '') {
                $request = $request->withOptions(['verify' => $caBundle]);
            }

            $response = $request->post(self::SITEVERIFY_URL, $payload);
        } catch (ConnectionException) {
            return false;
        }

        $success = $response->json('success');

        return $response->successful() && $success === true;
    }

    public function ensureValid(string $token, ?string $remoteIp = null): void
    {
        if (! $this->verify($token, $remoteIp)) {
            throw ValidationException::withMessages([
                'cf-turnstile-response' => [
                    'The security check could not be verified. Please try again.',
                ],
            ]);
        }
    }
}
