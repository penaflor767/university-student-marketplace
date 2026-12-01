<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    private const SPA_ORIGIN = 'http://localhost:3000';

    private Role $buyerRole;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_valid_credentials_authenticate_with_the_web_guard(): void
    {
        $user = User::factory()->create([
            'password' => 'valid-password',
        ]);
        $user->roles()->attach($this->buyerRole->getKey());

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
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
                'email' => 'unknown@example.test',
                'password' => 'incorrect-password',
            ]);

        $wrongPassword = $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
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
            ->postJson('/api/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
                'email' => 'not-an-email',
                'password' => 'valid-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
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
                    'email' => 'LIMITED@example.test',
                    'password' => 'incorrect-password',
                ])
                ->assertUnprocessable();
        }

        $this->withHeader('Origin', self::SPA_ORIGIN)
            ->postJson('/api/login', [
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
}
