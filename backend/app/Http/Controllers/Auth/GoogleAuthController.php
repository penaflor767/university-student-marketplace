<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use RuntimeException;

class GoogleAuthController extends Controller
{
    public function redirect(): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->loginRedirect('not_configured');
        }

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->loginRedirect('not_configured');
        }

        $providerError = $request->query('error');
        if (is_string($providerError) && $providerError !== '') {
            if (! $this->consumeValidState($request)) {
                return $this->loginRedirect('state');
            }

            return $this->loginRedirect(
                $providerError === 'access_denied' ? 'cancelled' : 'provider'
            );
        }

        $code = $request->query('code');
        if (! is_string($code) || trim($code) === '') {
            return $this->loginRedirect(
                $this->consumeValidState($request) ? 'provider' : 'state'
            );
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (InvalidStateException) {
            return $this->loginRedirect('state');
        } catch (Exception $exception) {
            Log::warning(
                'Google OAuth user retrieval failed.',
                $this->providerFailureContext($exception)
            );

            return $this->loginRedirect('provider');
        }

        if (! $this->hasVerifiedEmail($googleUser)) {
            return $this->loginRedirect('unverified_email');
        }

        $email = mb_strtolower(trim((string) $googleUser->getEmail()));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || trim((string) $googleUser->getId()) === '') {
            return $this->loginRedirect('provider');
        }

        if (! $this->hasAllowedEmailDomain($email)) {
            return $this->loginRedirect('university_email');
        }

        $name = trim((string) $googleUser->getName());
        if ($name === '') {
            $name = Str::before($email, '@');
        }

        try {
            $user = DB::transaction(function () use ($email, $name): User {
                $existingUser = User::query()
                    ->whereRaw('LOWER(email) = LOWER(?)', [$email])
                    ->lockForUpdate()
                    ->first();

                if ($existingUser) {
                    return $existingUser;
                }

                $buyerRole = Role::query()->where('slug', 'buyer')->firstOrFail();
                $user = User::query()->create([
                    'name' => $name,
                    'username' => $this->newUsername(),
                    'email' => $email,
                    'password' => Str::random(64),
                ]);
                $user->email_verified_at = now();
                $user->save();
                $user->roles()->attach($buyerRole->getKey());

                return $user;
            });
        } catch (QueryException $exception) {
            $user = User::query()
                ->whereRaw('LOWER(email) = LOWER(?)', [$email])
                ->first();

            if (! $user) {
                throw $exception;
            }
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->to($this->frontendUrl().'/dashboard');
    }

    private function hasVerifiedEmail(SocialiteUser $googleUser): bool
    {
        $rawUser = $googleUser->getRaw();
        $verified = $rawUser['email_verified'] ?? $rawUser['verified_email'] ?? false;

        return $verified === true;
    }

    private function hasAllowedEmailDomain(string $email): bool
    {
        $separator = strrpos($email, '@');
        if ($separator === false) {
            return false;
        }

        $domain = mb_strtolower(substr($email, $separator + 1));
        $allowedDomains = config('services.google.allowed_email_domains', []);

        return is_array($allowedDomains)
            && in_array($domain, $allowedDomains, true);
    }

    private function isConfigured(): bool
    {
        foreach (['client_id', 'client_secret', 'redirect'] as $key) {
            $value = config('services.google.'.$key);
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    private function consumeValidState(Request $request): bool
    {
        $expectedState = $request->session()->pull('state');
        $receivedState = $request->query('state');

        return is_string($expectedState)
            && $expectedState !== ''
            && is_string($receivedState)
            && hash_equals($expectedState, $receivedState);
    }

    private function providerFailureContext(Exception $exception): array
    {
        $context = ['exception' => $exception::class];

        if ($exception instanceof TransferException) {
            $requestUri = $exception->getRequest()->getUri();
            if ($requestUri->getHost() === 'www.googleapis.com') {
                $context['request_host'] = $requestUri->getHost();
                $context['request_path'] = $requestUri->getPath();
            }
        }

        if ($exception instanceof ConnectException
            && preg_match('/\bcURL error (\d+):/i', $exception->getMessage(), $matches) === 1) {
            $context['curl_error_code'] = (int) $matches[1];
        }

        if ($exception instanceof RequestException && ($response = $exception->getResponse())) {
            $context['http_status'] = $response->getStatusCode();
            $payload = json_decode((string) $response->getBody(), true);
            $providerError = is_array($payload) ? ($payload['error'] ?? null) : null;

            if (is_string($providerError) && preg_match('/\A[a-z0-9_-]{1,64}\z/i', $providerError) === 1) {
                $context['provider_error'] = $providerError;
            }
        }

        return $context;
    }

    private function frontendUrl(): string
    {
        return rtrim((string) config('services.google.frontend_url'), '/');
    }

    private function loginRedirect(string $error): RedirectResponse
    {
        return redirect()->to(
            $this->frontendUrl().'/login?oauth_error='.rawurlencode($error)
        );
    }

    private function newUsername(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $username = 'g'.Str::lower(Str::random(19));
            if (! User::query()->whereRaw('LOWER(username) = LOWER(?)', [$username])->exists()) {
                return $username;
            }
        }

        throw new RuntimeException('Could not generate a unique Google account username.');
    }
}
