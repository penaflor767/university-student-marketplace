<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RegisterUser;
use App\Services\TurnstileVerifier;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegisterController extends Controller
{
    private const USERNAME_REGEX = '/\A[A-Za-z][A-Za-z0-9_]{2,19}\z/';

    private const PASSWORD_REGEX = '/(*UCP)\A(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,}\z/u';

    public function store(
        Request $request,
        RegisterUser $registerUser,
        TurnstileVerifier $turnstile,
    ): JsonResponse {
        $captcha = $request->validate([
            'cf-turnstile-response' => ['required', 'string', 'max:2048'],
        ]);
        $turnstile->ensureValid($captcha['cf-turnstile-response'], $request->ip());

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'bail',
                'required',
                'string',
                'regex:'.self::USERNAME_REGEX,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (DB::table('users')
                        ->whereRaw('LOWER(username) = LOWER(?)', [$value])
                        ->exists()) {
                        $fail('The username has already been taken.');
                    }
                },
            ],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => [
                'bail',
                'required',
                'string',
                'regex:'.self::PASSWORD_REGEX,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail('The password must not exceed 72 bytes.');
                    }
                },
            ],
        ]);

        $user = $registerUser->handle([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ]);

        return response()->json([
            'message' => 'Registration successful.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
            ],
        ], 201);
    }
}
