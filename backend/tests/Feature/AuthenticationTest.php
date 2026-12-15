<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\TurnstileVerifier;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleSocialiteUser;
use Mockery;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    private const SPA_ORIGIN = 'http://localhost:3000';

    private const CAPTCHA_TOKEN = 'valid-test-turnstile-token';

    private PromiseInterface $turnstileFakeResponse;

    private bool $turnstileShouldTimeout = false;

    private Role $buyerRole;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.turnstile.secret_key' => 'unit-test-secret']);
        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect' => 'http://localhost:8000/api/auth/google/callback',
            'services.google.frontend_url' => 'http://localhost:3000',
            'services.google.allowed_email_domains' => ['example.test'],
        ]);
        $this->turnstileFakeResponse = Http::response([
            'success' => true,
            'hostname' => 'example.com',
        ]);
        Http::fake([
            TurnstileVerifier::SITEVERIFY_URL => function (): PromiseInterface {
                if ($this->turnstileShouldTimeout) {
                    throw new ConnectionException('Simulated timeout.');
                }

                return $this->turnstileFakeResponse;
            },
        ]);
        Http::preventStrayRequests();

        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username', 20);
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username))');

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('slug', 50)->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('user_roles', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'role_id']);
            $table->index('role_id');
        });

        $this->buyerRole = Role::query()->create([
            'name' => 'Buyer',
            'slug' => 'buyer',
            'description' => 'Marketplace buyer.',
        ]);
        Role::query()->create([
            'name' => 'Seller',
            'slug' => 'seller',
            'description' => 'Marketplace seller.',
        ]);
        $this->adminRole = Role::query()->create([
            'name' => 'Admin',
            'slug' => 'admin',
            'description' => 'Marketplace administrator.',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_valid_turnstile_allows_registration_and_sends_siteverify_fields(): void
    {
        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'CAPTCHA Registration',
            'username' => 'CaptchaStudent',
            'email' => 'captcha-registration@example.test',
            'password' => 'Aa1!valid',
        ])->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'captcha-registration@example.test',
            'username' => 'CaptchaStudent',
        ]);
        $this->assertGuest('web');
        Http::assertSent(function (HttpRequest $request): bool {
            $data = $request->data();

            return $request->url() === TurnstileVerifier::SITEVERIFY_URL
                && ($data['secret'] ?? null) === 'unit-test-secret'
                && ($data['response'] ?? null) === self::CAPTCHA_TOKEN
                && isset($data['remoteip']);
        });
    }

    public function test_invalid_turnstile_rejects_registration_without_creating_a_user(): void
    {
        $this->fakeTurnstileResponse([
            'success' => false,
            'error-codes' => ['invalid-input-response'],
        ]);

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Rejected Registration',
            'username' => 'RejectedStudent',
            'email' => 'rejected-registration@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertDatabaseMissing('users', [
            'email' => 'rejected-registration@example.test',
        ]);
        $this->assertGuest('web');
    }

    public function test_expired_turnstile_token_rejects_registration(): void
    {
        $this->fakeTurnstileResponse([
            'success' => false,
            'error-codes' => ['timeout-or-duplicate'],
        ]);

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Expired CAPTCHA',
            'username' => 'ExpiredStudent',
            'email' => 'expired-captcha@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['response'] ?? null) === self::CAPTCHA_TOKEN
        );
        $this->assertDatabaseMissing('users', [
            'email' => 'expired-captcha@example.test',
        ]);
    }

    public function test_invalid_siteverify_json_response_rejects_registration(): void
    {
        $this->turnstileFakeResponse = Http::response('not-json');

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Malformed CAPTCHA Response',
            'username' => 'MalformedStudent',
            'email' => 'malformed-captcha@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertDatabaseMissing('users', [
            'email' => 'malformed-captcha@example.test',
        ]);
    }

    public function test_missing_turnstile_rejects_registration_without_siteverify_request(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Missing CAPTCHA',
            'username' => 'MissingCaptcha',
            'email' => 'missing-captcha@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        Http::assertNothingSent();
        $this->assertDatabaseMissing('users', [
            'email' => 'missing-captcha@example.test',
        ]);
    }

    public function test_turnstile_timeout_rejects_registration_without_creating_a_user(): void
    {
        $this->turnstileShouldTimeout = true;

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Timed Out Registration',
            'username' => 'TimeoutStudent',
            'email' => 'timeout-registration@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertDatabaseMissing('users', [
            'email' => 'timeout-registration@example.test',
        ]);
    }

    public function test_registration_fails_closed_when_turnstile_secret_is_unconfigured(): void
    {
        config(['services.turnstile.secret_key' => null]);

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Unconfigured CAPTCHA',
            'username' => 'UnconfiguredUser',
            'email' => 'unconfigured-captcha@example.test',
            'password' => 'Aa1!valid',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        Http::assertNothingSent();
        $this->assertDatabaseMissing('users', [
            'email' => 'unconfigured-captcha@example.test',
        ]);
    }

    public function test_google_redirect_starts_the_socialite_flow(): void
    {
        $response = $this->get('/api/auth/google/redirect');
        $response->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('test-google-client-id', $query['client_id'] ?? null);
        $this->assertSame(
            'http://localhost:8000/api/auth/google/callback',
            $query['redirect_uri'] ?? null
        );
        $this->assertNotEmpty($query['state'] ?? null);
        $this->assertSame($query['state'], session('state'));
    }

    public function test_google_callback_creates_buyer_and_establishes_sanctum_session(): void
    {
        $this->mockGoogleUser([
            'id' => 'google-subject-1',
            'name' => 'New Google User',
            'email' => 'new-google@example.test',
            'verified_email' => true,
        ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/dashboard');

        $user = User::query()->where('email', 'new-google@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(['buyer'], $user->roles()->pluck('slug')->all());

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.email', 'new-google@example.test');
    }

    public function test_google_callback_matches_existing_verified_email_without_changing_user_or_roles(): void
    {
        $existingUser = User::factory()->create([
            'name' => 'Original Account Name',
            'username' => 'OriginalGoogle',
            'email' => 'existing-google@example.test',
        ]);
        $sellerRole = Role::query()->where('slug', 'seller')->firstOrFail();
        $existingUser->roles()->attach([$sellerRole->getKey(), $this->adminRole->getKey()]);

        $this->mockGoogleUser([
            'id' => 'google-subject-2',
            'name' => 'Changed Google Name',
            'email' => 'EXISTING-GOOGLE@example.test',
            'verified_email' => true,
        ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/dashboard');

        $this->assertDatabaseCount('users', 1);
        $this->assertSame('Original Account Name', $existingUser->fresh()->name);
        $this->assertSame('OriginalGoogle', $existingUser->fresh()->username);
        $this->assertSame(['admin', 'seller'], $existingUser->roles()->orderBy('slug')->pluck('slug')->all());
        $this->assertAuthenticatedAs($existingUser, 'web');
    }

    public function test_google_callback_rejects_unverified_email_without_creating_a_user(): void
    {
        $this->mockGoogleUser([
            'id' => 'google-subject-3',
            'name' => 'Unverified User',
            'email' => 'unverified-google@example.test',
            'verified_email' => false,
        ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/login?oauth_error=unverified_email');

        $this->assertDatabaseMissing('users', [
            'email' => 'unverified-google@example.test',
        ]);
        $this->assertGuest('web');
    }

    public function test_google_callback_rejects_email_outside_allowed_university_domains(): void
    {
        config(['services.google.allowed_email_domains' => ['carsu.edu.ph']]);
        $this->mockGoogleUser([
            'id' => 'google-subject-outside-university',
            'name' => 'Outside University User',
            'email' => 'student@example.test',
            'verified_email' => true,
        ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/login?oauth_error=university_email');

        $this->assertDatabaseMissing('users', [
            'email' => 'student@example.test',
        ]);
        $this->assertGuest('web');
    }

    public function test_google_callback_requires_an_exact_allowed_email_domain(): void
    {
        config(['services.google.allowed_email_domains' => ['carsu.edu.ph']]);
        $this->mockGoogleUser([
            'id' => 'google-subject-spoofed-domain',
            'name' => 'Spoofed Domain User',
            'email' => 'student@carsu.edu.ph.attacker.test',
            'verified_email' => true,
        ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/login?oauth_error=university_email');

        $this->assertDatabaseMissing('users', [
            'email' => 'student@carsu.edu.ph.attacker.test',
        ]);
        $this->assertGuest('web');
    }

    public function test_google_callback_rejects_invalid_oauth_state(): void
    {
        $this->withSession(['state' => 'expected-state']);
        $this->get('/api/auth/google/callback?state=invalid-state&code=authorization-code')
            ->assertRedirect('http://localhost:3000/login?oauth_error=state');

        $this->assertGuest('web');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_google_callback_handles_provider_failure_without_authenticating(): void
    {
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')
            ->once()
            ->andThrow(new ClientException(
                'Sensitive response details must not be logged.',
                new Request('POST', 'https://www.googleapis.com/oauth2/v4/token'),
                new Response(401, [], json_encode([
                    'error' => 'invalid_client',
                    'error_description' => 'mock-secret-value',
                ]))
            ));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
        Log::shouldReceive('warning')
            ->once()
            ->with('Google OAuth user retrieval failed.', [
                'exception' => ClientException::class,
                'request_host' => 'www.googleapis.com',
                'request_path' => '/oauth2/v4/token',
                'http_status' => 401,
                'provider_error' => 'invalid_client',
            ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/login?oauth_error=provider');

        $this->assertGuest('web');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_google_callback_logs_safe_connection_error_details(): void
    {
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')
            ->once()
            ->andThrow(new ConnectException(
                'cURL error 60: diagnostic details must not be logged.',
                new Request('POST', 'https://www.googleapis.com/oauth2/v4/token')
            ));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
        Log::shouldReceive('warning')
            ->once()
            ->with('Google OAuth user retrieval failed.', [
                'exception' => ConnectException::class,
                'request_host' => 'www.googleapis.com',
                'request_path' => '/oauth2/v4/token',
                'curl_error_code' => 60,
            ]);

        $this->googleCallback()
            ->assertRedirect('http://localhost:3000/login?oauth_error=provider');
    }

    public function test_google_consent_cancellation_returns_to_login(): void
    {
        $this->withSession(['state' => 'oauth-test-state'])
            ->get('/api/auth/google/callback?error=access_denied&state=oauth-test-state')
            ->assertRedirect('http://localhost:3000/login?oauth_error=cancelled');

        $this->assertGuest('web');
    }

    public function test_google_callback_does_not_create_duplicate_users(): void
    {
        $googleUser = GoogleSocialiteUser::fake([
            'id' => 'google-subject-4',
            'name' => 'Repeated Google User',
            'email' => 'repeated-google@example.test',
            'verified_email' => true,
        ]);
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')->twice()->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);

        $this->googleCallback('first-oauth-state')
            ->assertRedirect('http://localhost:3000/dashboard');
        $this->googleCallback('second-oauth-state')
            ->assertRedirect('http://localhost:3000/dashboard');

        $this->assertDatabaseCount('users', 1);
        $user = User::query()->where('email', 'repeated-google@example.test')->firstOrFail();
        $this->assertSame(['buyer'], $user->roles()->pluck('slug')->all());
    }

    public function test_google_redirect_reports_missing_configuration_safely(): void
    {
        config(['services.google.client_secret' => '']);

        $this->get('/api/auth/google/redirect')
            ->assertRedirect('http://localhost:3000/login?oauth_error=not_configured');
    }

    public function test_invalid_turnstile_rejects_login_without_authenticating(): void
    {
        $user = User::factory()->create();
        $this->fakeTurnstileResponse([
            'success' => false,
            'error-codes' => ['invalid-input-response'],
        ]);

        $this->postJson('/api/login', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'email' => $user->email,
            'password' => 'valid-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertGuest('web');
    }

    public function test_missing_turnstile_rejects_login_without_siteverify_or_authentication(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        Http::assertNothingSent();
        $this->assertGuest('web');
    }

    public function test_turnstile_service_failure_rejects_login_without_authenticating(): void
    {
        $user = User::factory()->create();
        $this->fakeTurnstileResponse(['message' => 'Service unavailable.'], 503);

        $this->postJson('/api/login', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'email' => $user->email,
            'password' => 'valid-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertGuest('web');
    }

    public function test_valid_credentials_authenticate_with_the_web_guard(): void
    {
        $user = User::factory()->create([
            'password' => 'valid-password',
        ]);
        $user->roles()->attach($this->buyerRole->getKey());

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => $user->email,
                'password' => 'valid-password',
                'role' => 'admin',
                'is_admin' => true,
                'role_id' => 999,
            ])
            ->assertOk()
            ->assertExactJson([
                'message' => 'Login successful.',
            ]);

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame(['buyer'], $user->roles()->pluck('slug')->all());
    }

    public function test_invalid_credentials_use_the_same_generic_error(): void
    {
        $user = User::factory()->create();

        $unknownEmail = $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => 'unknown@example.test',
                'password' => 'incorrect-password',
            ]);

        $wrongPassword = $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => $user->email,
                'password' => 'incorrect-password',
            ]);

        $unknownEmail->assertUnprocessable();
        $wrongPassword->assertUnprocessable();
        $this->assertSame($unknownEmail->json(), $wrongPassword->json());
    }

    public function test_login_validates_credentials_and_rejects_bcrypt_oversized_passwords(): void
    {
        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => 'not-an-email',
                'password' => 'valid-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => 'user@example.test',
                'password' => str_repeat('x', 73),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_login_is_limited_to_five_attempts_per_minute(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withHeader('Origin', self::SPA_ORIGIN)
                ->postJson('/api/login', [
                    'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                    'email' => 'LIMITED@example.test',
                    'password' => 'incorrect-password',
                ])
                ->assertUnprocessable();
        }

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'email' => 'limited@example.test',
                'password' => 'incorrect-password',
            ])
            ->assertTooManyRequests();
    }

    public function test_user_endpoint_requires_authentication_and_returns_safe_user_data(): void
    {
        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->getJson('/api/user')
            ->assertUnauthorized();

        $user = User::factory()->create();
        $user->roles()->attach($this->buyerRole->getKey());

        $this->actingAs($user, 'web')
            ->withHeader('Origin', self::SPA_ORIGIN)
            ->getJson('/api/user')
            ->assertOk()
            ->assertExactJson([
                'user' => [
                    'id' => $user->getKey(),
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'roles' => ['buyer'],
                ],
            ]);
    }

    public function test_role_access_endpoints_require_authentication(): void
    {
        foreach (['buyer', 'seller', 'admin'] as $area) {
            $this->withHeader('Origin', self::SPA_ORIGIN)
                ->getJson("/api/{$area}/access")
                ->assertUnauthorized()
                ->assertJson([
                    'message' => 'Unauthenticated.',
                ]);
        }
    }

    public function test_buyer_can_access_only_buyer_area(): void
    {
        $user = $this->userWithRoles('buyer');

        $this->actingAs($user, 'web')
            ->getJson('/api/buyer/access')
            ->assertOk()
            ->assertExactJson([
                'message' => 'Authorized for buyer area.',
                'area' => 'buyer',
            ]);

        $this->getJson('/api/seller/access')->assertForbidden();
        $this->getJson('/api/admin/access')->assertForbidden();
    }

    public function test_seller_can_access_only_seller_area(): void
    {
        $user = $this->userWithRoles('seller');

        $this->actingAs($user, 'web')
            ->getJson('/api/seller/access')
            ->assertOk()
            ->assertExactJson([
                'message' => 'Authorized for seller area.',
                'area' => 'seller',
            ]);

        $this->getJson('/api/buyer/access')->assertForbidden();
        $this->getJson('/api/admin/access')->assertForbidden();
    }

    public function test_admin_only_has_admin_area_access_by_default(): void
    {
        $user = $this->userWithRoles('admin');

        $this->actingAs($user, 'web')
            ->getJson('/api/admin/access')
            ->assertOk()
            ->assertExactJson([
                'message' => 'Authorized for admin area.',
                'area' => 'admin',
            ]);

        $this->getJson('/api/buyer/access')->assertForbidden();
        $this->getJson('/api/seller/access')->assertForbidden();
    }

    public function test_user_with_multiple_assigned_roles_can_access_each_matching_area(): void
    {
        $user = $this->userWithRoles('buyer', 'seller');

        Route::middleware(['auth:sanctum', 'role:buyer,seller'])
            ->get('/api/multi-role/access', fn () => response()->json(['area' => 'multi-role']));

        $this->actingAs($user, 'web')
            ->getJson('/api/buyer/access')
            ->assertOk();

        $this->getJson('/api/seller/access')
            ->assertOk()
            ->assertExactJson([
                'message' => 'Authorized for seller area.',
                'area' => 'seller',
            ]);

        $this->getJson('/api/multi-role/access')
            ->assertOk()
            ->assertExactJson(['area' => 'multi-role']);

        $this->getJson('/api/admin/access')->assertForbidden();
    }

    public function test_logout_invalidates_authentication_and_protects_the_user_endpoint(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'web')
            ->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson([
                'message' => 'Logout successful.',
            ]);

        $this->assertGuest('web');

        $this->app['auth']->forgetGuards();

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->getJson('/api/user')
            ->assertUnauthorized();
    }

    public function test_sanctum_csrf_cookie_endpoint_is_registered(): void
    {
        $this->get('/sanctum/csrf-cookie')
            ->assertNoContent()
            ->assertCookie('XSRF-TOKEN');
    }

    public function test_cors_allows_the_configured_origin_with_credentials(): void
    {
        $response = $this->call('OPTIONS', '/api/login', [], [], [], [
            'HTTP_ORIGIN' => self::SPA_ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::SPA_ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $this->assertNotContains('*', config('cors.allowed_origins'));
    }

    public function test_existing_registration_endpoint_still_creates_a_buyer(): void
    {
        $response = $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Registration Test',
            'username' => 'Registration_Test',
            'email' => 'registration-test@example.test',
            'password' => 'Aa1!'.str_repeat('x', 68),
            'role' => 'admin',
            'role_id' => $this->adminRole->getKey(),
            'is_admin' => true,
        ]);

        $response->assertCreated();
        $response->assertExactJson([
            'message' => 'Registration successful.',
            'user' => [
                'id' => $response->json('user.id'),
                'name' => 'Registration Test',
                'username' => 'Registration_Test',
                'email' => 'registration-test@example.test',
            ],
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'registration-test@example.test',
            'username' => 'Registration_Test',
        ]);

        $user = User::query()->where('email', 'registration-test@example.test')->firstOrFail();
        $this->assertSame(['buyer'], $user->roles()->pluck('slug')->all());
    }

    public function test_registration_rejects_invalid_usernames(): void
    {
        $usernames = [
            '',
            'ab',
            'A'.str_repeat('b', 20),
            'User Name',
            'user-name',
            '1username',
        ];

        foreach ($usernames as $index => $username) {
            $this->postJson('/api/register', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'name' => 'Invalid Username',
                'username' => $username,
                'email' => "invalid-username-{$index}@example.test",
                'password' => 'Aa1!valid',
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['username']);
        }
    }

    public function test_registration_enforces_case_insensitive_username_uniqueness(): void
    {
        User::factory()->create([
            'username' => 'TakenName',
        ]);

        foreach (['TakenName', 'takenname'] as $index => $username) {
            $this->postJson('/api/register', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'name' => 'Duplicate Username',
                'username' => $username,
                'email' => "duplicate-username-{$index}@example.test",
                'password' => 'Aa1!valid',
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['username']);
        }
    }

    public function test_registration_enforces_password_complexity_and_byte_limit(): void
    {
        $passwords = [
            'aa1!valid',
            'AA1!VALID',
            'Aa!valid!',
            'Aa1validx',
            'Aa1!word word',
            'Aa1!'.str_repeat('x', 69),
        ];

        foreach ($passwords as $index => $password) {
            $this->postJson('/api/register', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'name' => 'Invalid Password',
                'username' => "PasswordCase{$index}",
                'email' => "invalid-password-{$index}@example.test",
                'password' => $password,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['password']);
        }
    }

    public function test_registration_counts_multibyte_password_length_in_bytes(): void
    {
        $password = 'Aa1!'.str_repeat('é', 35);
        $this->assertGreaterThan(72, strlen($password));

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Multibyte Password',
            'username' => 'MultibyteUser',
            'email' => 'multibyte-password@example.test',
            'password' => $password,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_registration_rejects_unicode_whitespace_in_passwords(): void
    {
        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Whitespace Password',
            'username' => 'WhitespaceUser',
            'email' => 'whitespace-password@example.test',
            'password' => "Aa1!word\u{00A0}word",
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_registration_rejects_non_string_passwords_as_validation_errors(): void
    {
        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Non-string Password',
            'username' => 'NonStringPassword',
            'email' => 'non-string-password@example.test',
            'password' => ['Aa1!valid'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_registration_accepts_a_valid_username_and_72_byte_password(): void
    {
        $password = 'Aa1!'.str_repeat('x', 68);
        $this->assertSame(72, strlen($password));

        $this->postJson('/api/register', [
            'cf-turnstile-response' => self::CAPTCHA_TOKEN,
            'name' => 'Valid Registration',
            'username' => 'Valid_User9',
            'email' => 'valid-registration@example.test',
            'password' => $password,
        ])
            ->assertCreated()
            ->assertJsonPath('user.username', 'Valid_User9');
    }

    public function test_registration_accepts_username_and_password_length_boundaries(): void
    {
        foreach ([
            ['username' => 'Ab1', 'email' => 'minimum-username@example.test'],
            [
                'username' => 'A'.str_repeat('b', 19),
                'email' => 'maximum-username@example.test',
            ],
        ] as $values) {
            $this->postJson('/api/register', [
                'cf-turnstile-response' => self::CAPTCHA_TOKEN,
                'name' => 'Boundary Registration',
                'username' => $values['username'],
                'email' => $values['email'],
                'password' => 'Aa1!aaaa',
            ])
                ->assertCreated()
                ->assertJsonPath('user.username', $values['username']);
        }
    }

    private function userWithRoles(string ...$slugs): User
    {
        $roles = Role::query()->whereIn('slug', $slugs)->get();
        $this->assertCount(count($slugs), $roles);

        $user = User::factory()->create();
        $user->roles()->attach($roles->modelKeys());

        return $user;
    }

    private function fakeTurnstileResponse(array $body, int $status = 200): void
    {
        $this->turnstileFakeResponse = Http::response($body, $status);
        $this->turnstileShouldTimeout = false;
    }

    private function mockGoogleUser(array $attributes): void
    {
        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')
            ->once()
            ->andReturn(GoogleSocialiteUser::fake($attributes));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
    }

    private function googleCallback(string $state = 'oauth-test-state')
    {
        $this->withSession(['state' => $state]);

        return $this->get('/api/auth/google/callback?'.http_build_query([
            'state' => $state,
            'code' => 'mock-authorization-code',
        ]));
    }
}
