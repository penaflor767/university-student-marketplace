<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketplaceCheckoutTest extends TestCase
{
    private User $buyer;

    private User $seller;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.xendit.secret_key' => 'unit-test-xendit-key',
            'services.xendit.callback_token' => 'unit-test-callback-token',
            'services.xendit.api_url' => 'https://api.xendit.co',
            'services.xendit.frontend_url' => 'http://localhost:3000',
            'services.xendit.country' => 'PH',
            'services.xendit.currency' => 'PHP',
            'services.marketplace.checkout_mode' => 'xendit',
        ]);

        foreach (['order_items', 'orders', 'cart_items', 'listings', 'categories', 'user_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username', 20)->unique();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('slug', 50)->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });
        Schema::create('user_roles', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'role_id']);
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->string('image_path')->nullable();
            $table->integer('available_quantity');
            $table->string('item_condition', 20);
            $table->string('status', 20)->default('available');
            $table->timestamps();
        });
        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('listings')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->timestamps();
            $table->unique(['user_id', 'listing_id']);
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('order_number')->unique();
            $table->foreignId('buyer_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->char('currency', 3);
            $table->string('payment_method', 50)->nullable();
            $table->decimal('total_amount', 10, 2);
            $table->string('xendit_payment_session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('listings')->restrictOnDelete();
            $table->string('listing_name', 200);
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });

        $buyerRole = Role::query()->create(['name' => 'Buyer', 'slug' => 'buyer']);
        Role::query()->create(['name' => 'Seller', 'slug' => 'seller']);
        $this->buyer = User::query()->create([
            'name' => 'Buyer Student',
            'username' => 'buyer_student',
            'email' => 'buyer@example.test',
            'password' => 'Aa1!password',
        ]);
        $this->seller = User::query()->create([
            'name' => 'Seller Student',
            'username' => 'seller_student',
            'email' => 'seller@example.test',
            'password' => 'Aa1!password',
        ]);
        $this->buyer->roles()->attach($buyerRole->getKey());
        $this->category = Category::query()->create([
            'name' => 'Books',
            'slug' => 'books',
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach (['order_items', 'orders', 'cart_items', 'listings', 'categories', 'user_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_buyer_checkout_uses_database_prices_and_reserves_inventory(): void
    {
        $listing = $this->listing('125.50', 3);
        $this->actingAs($this->buyer, 'web');
        $this->postJson('/api/cart/items', [
            'listing_id' => $listing->getKey(),
            'quantity' => 2,
        ])->assertCreated();

        Http::fake([
            'api.xendit.co/sessions' => Http::response([
                'payment_session_id' => 'ps-test-100',
                'payment_link_url' => 'https://dev.xen.to/test-checkout',
                'expires_at' => '2026-12-03T12:00:00Z',
            ], 201),
        ]);

        $response = $this->postJson('/api/orders', ['amount' => '0.01']);

        $response->assertCreated()
            ->assertJsonPath('data.total_amount', '251.00')
            ->assertJsonPath('data.currency', 'PHP')
            ->assertJsonPath('data.checkout_url', 'https://dev.xen.to/test-checkout');

        $orderNumber = $response->json('data.order_number');
        $this->assertDatabaseHas('orders', [
            'order_number' => $orderNumber,
            'status' => 'pending',
            'total_amount' => '251.00',
            'xendit_payment_session_id' => 'ps-test-100',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 1,
        ]);
        $this->assertDatabaseHas('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
            'quantity' => 2,
        ]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.xendit.co/sessions'
            && $request->data()['amount'] === 251.0
            && $request->data()['currency'] === 'PHP'
            && $request->data()['reference_id'] === $orderNumber
            && $request->data()['items'] === [[
                'reference_id' => 'orderitem1',
                'name' => 'Student book',
                'type' => 'PHYSICAL_PRODUCT',
                'net_unit_amount' => 125.5,
                'quantity' => 2,
                'category' => 'Books',
                'currency' => 'PHP',
            ]]
            && $request->data()['customer']['reference_id']
                === 'user'.$this->buyer->getKey().'order'.str_replace('-', '', $orderNumber)
            && ! array_key_exists('success_return_url', $request->data())
            && ! array_key_exists('cancel_return_url', $request->data())
            && $request->hasHeader('Authorization'));
    }

    public function test_cancelled_checkout_is_verified_with_xendit_and_keeps_cart_items(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);
        CartItem::query()
            ->where('user_id', $this->buyer->getKey())
            ->where('listing_id', $listing->getKey())
            ->delete();

        Http::fake([
            'api.xendit.co/sessions/ps-test-100' => Http::sequence()
                ->push([
                    'payment_session_id' => 'ps-test-100',
                    'reference_id' => $order->order_number,
                    'amount' => 80,
                    'currency' => 'PHP',
                    'session_type' => 'PAY',
                    'status' => 'ACTIVE',
                ])
                ->push([
                    'payment_session_id' => 'ps-test-100',
                    'reference_id' => $order->order_number,
                    'amount' => 80,
                    'currency' => 'PHP',
                    'session_type' => 'PAY',
                    'status' => 'CANCELED',
                ]),
            'api.xendit.co/sessions/ps-test-100/cancel' => Http::response([
                'payment_session_id' => 'ps-test-100',
                'status' => 'CANCELED',
            ]),
        ]);

        $this->postJson('/api/orders/'.$order->order_number.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.checkout_url', null);

        $this->assertDatabaseHas('orders', [
            'id' => $order->getKey(),
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 4,
            'status' => 'available',
        ]);
        $this->assertDatabaseHas('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
            'quantity' => 2,
        ]);
    }

    public function test_buyer_cannot_start_a_second_checkout_while_one_is_pending(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);

        $this->postJson('/api/orders')
            ->assertConflict()
            ->assertJsonPath('message', 'You already have an unpaid order. Finish or cancel that checkout before starting another.')
            ->assertJsonStructure(['data' => ['order_number']]);
        $this->getJson('/api/cart')
            ->assertOk()
            ->assertJsonPath('pending_order_number', $order->order_number);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_expired_webhook_releases_inventory_only_once(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);
        CartItem::query()
            ->where('user_id', $this->buyer->getKey())
            ->where('listing_id', $listing->getKey())
            ->delete();

        $payload = [
            'event' => 'payment_session.expired',
            'data' => [
                'payment_session_id' => 'ps-test-100',
                'reference_id' => $order->order_number,
                'amount' => 80,
                'currency' => 'PHP',
                'session_type' => 'PAY',
                'status' => 'EXPIRED',
            ],
        ];
        $this->withHeader('x-callback-token', 'unit-test-callback-token')
            ->postJson('/api/webhooks/xendit', $payload)
            ->assertOk();
        $this->withHeader('x-callback-token', 'unit-test-callback-token')
            ->postJson('/api/webhooks/xendit', $payload)
            ->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->getKey(),
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 4,
            'status' => 'available',
        ]);
        $this->assertDatabaseHas('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
            'quantity' => 2,
        ]);
    }

    public function test_verified_completed_webhook_marks_order_paid(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);

        $this->withHeader('x-callback-token', 'unit-test-callback-token')
            ->postJson('/api/webhooks/xendit', [
                'event' => 'payment_session.completed',
                'data' => [
                    'payment_session_id' => 'ps-test-100',
                    'reference_id' => $order->order_number,
                    'amount' => 80,
                    'currency' => 'PHP',
                    'session_type' => 'PAY',
                    'status' => 'COMPLETED',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('received', true);

        $this->assertDatabaseHas('orders', [
            'id' => $order->getKey(),
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 2,
            'status' => 'available',
        ]);
        $this->assertDatabaseMissing('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
        ]);
    }

    public function test_order_status_refresh_marks_completed_xendit_session_paid(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);

        Http::fake([
            'api.xendit.co/sessions/ps-test-100' => Http::response([
                'payment_session_id' => 'ps-test-100',
                'reference_id' => $order->order_number,
                'amount' => 80,
                'currency' => 'PHP',
                'session_type' => 'PAY',
                'status' => 'COMPLETED',
                'payment_id' => 'pay-test-100',
            ]),
        ]);

        $this->postJson('/api/orders/'.$order->order_number.'/sync')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('orders', [
            'id' => $order->getKey(),
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 2,
        ]);
        $this->assertDatabaseMissing('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
        ]);
    }

    public function test_completed_payment_removes_ordered_cart_item_even_if_cart_quantity_changed(): void
    {
        $listing = $this->listing('40.00', 4);
        $order = $this->startCheckout($listing);

        $this->patchJson('/api/cart/items/'.$listing->getKey(), ['quantity' => 1])
            ->assertOk();

        Http::fake([
            'api.xendit.co/sessions/ps-test-100' => Http::response([
                'payment_session_id' => 'ps-test-100',
                'reference_id' => $order->order_number,
                'amount' => 80,
                'currency' => 'PHP',
                'session_type' => 'PAY',
                'status' => 'COMPLETED',
                'payment_id' => 'pay-test-100',
            ]),
        ]);

        $this->postJson('/api/orders/'.$order->order_number.'/sync')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseMissing('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
        ]);
    }

    public function test_webhook_rejects_invalid_callback_token_without_querying_xendit(): void
    {
        Http::fake();

        $this->postJson('/api/webhooks/xendit', [
            'event' => 'payment_session.completed',
            'data' => ['payment_session_id' => 'ps-any'],
        ])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_webhook_does_not_mark_order_paid_when_remote_amount_mismatches(): void
    {
        $listing = $this->listing('75.00', 2);
        $order = $this->startCheckout($listing);

        $this->withHeader('x-callback-token', 'unit-test-callback-token')
            ->postJson('/api/webhooks/xendit', [
                'event' => 'payment_session.completed',
                'data' => [
                    'payment_session_id' => 'ps-test-100',
                    'reference_id' => $order->order_number,
                    'amount' => 1,
                    'currency' => 'PHP',
                    'session_type' => 'PAY',
                    'status' => 'COMPLETED',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ignored', true);

        $this->assertDatabaseHas('orders', [
            'id' => $order->getKey(),
            'status' => 'pending',
        ]);
    }

    public function test_gateway_failure_keeps_cart_and_does_not_reserve_stock(): void
    {
        $listing = $this->listing('75.00', 2);
        Log::spy();

        $this->actingAs($this->buyer, 'web');
        $this->postJson('/api/cart/items', [
            'listing_id' => $listing->getKey(),
            'quantity' => 1,
        ])->assertCreated();

        Http::fake([
            'api.xendit.co/sessions' => Http::response([
                'error_code' => 'TEST_PROVIDER_ERROR',
                'message' => 'provider error',
            ], 503),
        ]);

        $response = $this->postJson('/api/orders');

        $response->assertStatus(502)
            ->assertJsonPath('message', 'Xendit could not create the payment session. Your cart is unchanged; please try again.');
        $this->assertDatabaseHas('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 2,
        ]);
        $this->assertDatabaseHas('orders', [
            'buyer_id' => $this->buyer->getKey(),
            'status' => 'failed',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Xendit payment session request failed.', [
                'status' => 503,
                'error_code' => 'TEST_PROVIDER_ERROR',
            ]);
    }

    public function test_demo_checkout_records_selected_method_without_calling_xendit(): void
    {
        config(['services.marketplace.checkout_mode' => 'demo']);

        $listing = $this->listing('75.00', 2);
        $this->actingAs($this->buyer, 'web');
        $this->postJson('/api/cart/items', [
            'listing_id' => $listing->getKey(),
            'quantity' => 1,
        ])->assertCreated();

        Http::fake();

        $response = $this->postJson('/api/orders', ['payment_method' => 'gcash']);

        $response->assertCreated()
            ->assertJsonPath('message', 'Demo checkout completed. No payment was collected.')
            ->assertJsonPath('data.status', 'simulated')
            ->assertJsonPath('data.payment_mode', 'demo')
            ->assertJsonPath('data.payment_method', 'gcash')
            ->assertJsonPath('data.checkout_url', null);

        $this->assertDatabaseHas('orders', [
            'order_number' => $response->json('data.order_number'),
            'status' => 'simulated',
            'payment_method' => 'gcash',
            'xendit_payment_session_id' => null,
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $listing->getKey(),
            'available_quantity' => 1,
        ]);
        $this->assertDatabaseMissing('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
        ]);
        Http::assertNothingSent();
    }

    public function test_demo_checkout_requires_a_supported_payment_method(): void
    {
        config(['services.marketplace.checkout_mode' => 'demo']);

        $listing = $this->listing('75.00', 2);
        $this->actingAs($this->buyer, 'web');
        $this->postJson('/api/cart/items', [
            'listing_id' => $listing->getKey(),
        ])->assertCreated();

        $this->postJson('/api/orders', ['payment_method' => 'made_up_method'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $this->assertDatabaseHas('cart_items', [
            'user_id' => $this->buyer->getKey(),
            'listing_id' => $listing->getKey(),
        ]);
    }

    public function test_seller_can_activate_and_publish_a_listing(): void
    {
        $this->actingAs($this->buyer, 'web')
            ->postJson('/api/seller/activate')
            ->assertOk();

        $this->postJson('/api/seller/listings', [
            'category_id' => $this->category->getKey(),
            'name' => 'Calculus textbook',
            'description' => 'Used for one semester.',
            'price' => '350.00',
            'available_quantity' => 1,
            'item_condition' => 'good',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Calculus textbook');

        $this->assertTrue($this->buyer->fresh()->hasRole('seller'));
        $this->assertDatabaseHas('listings', [
            'seller_id' => $this->buyer->getKey(),
            'name' => 'Calculus textbook',
            'status' => 'available',
        ]);
    }

    public function test_seller_can_remove_only_their_own_available_listings(): void
    {
        $sellerRole = Role::query()->where('slug', 'seller')->firstOrFail();
        $this->buyer->roles()->attach($sellerRole->getKey());

        $ownedListing = $this->listing('75.00', 2);
        $ownedListing->update(['seller_id' => $this->buyer->getKey()]);
        $otherListing = $this->listing('50.00', 1);
        $this->actingAs($this->buyer, 'web');

        $this->deleteJson('/api/seller/listings/'.$ownedListing->getKey())
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->deleteJson('/api/seller/listings/'.$otherListing->getKey())
            ->assertNotFound();

        $this->assertDatabaseHas('listings', [
            'id' => $ownedListing->getKey(),
            'status' => 'inactive',
        ]);
        $this->assertDatabaseHas('listings', [
            'id' => $otherListing->getKey(),
            'status' => 'available',
        ]);
        $this->getJson('/api/listings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $otherListing->getKey());
    }

    public function test_category_endpoint_includes_handmade_food_and_general_student_goods(): void
    {
        app(CategorySeeder::class)->run();

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'handmade-crafts'])
            ->assertJsonFragment(['slug' => 'food-snacks'])
            ->assertJsonFragment(['slug' => 'bags-accessories'])
            ->assertJsonFragment(['slug' => 'clothing'])
            ->assertJsonFragment(['slug' => 'other'])
            ->assertJsonFragment(['slug' => 'food-and-beverages'])
            ->assertJsonFragment(['slug' => 'school-and-study-essentials'])
            ->assertJsonFragment(['slug' => 'clothing-and-thrifting'])
            ->assertJsonFragment(['slug' => 'digital-goods-and-services']);
    }

    public function test_seller_can_upload_a_listing_image_and_api_returns_its_url(): void
    {
        Storage::fake('public');
        $imageContents = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=',
            true,
        );
        $this->assertIsString($imageContents);

        $this->actingAs($this->buyer, 'web')
            ->postJson('/api/seller/activate')
            ->assertOk();

        $response = $this->post('/api/seller/listings', [
            'category_id' => $this->category->getKey(),
            'name' => 'Crochet flower',
            'description' => 'Handmade yarn flower.',
            'price' => '120.00',
            'available_quantity' => 1,
            'item_condition' => 'new',
            'image' => UploadedFile::fake()->createWithContent('crochet-flower.png', $imageContents),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Crochet flower');

        $listing = Listing::query()->where('name', 'Crochet flower')->firstOrFail();
        $this->assertIsString($listing->image_path);
        Storage::disk('public')->assertExists($listing->image_path);
        $this->assertSame(
            Storage::disk('public')->url($listing->image_path),
            $response->json('data.image_url'),
        );
    }

    private function listing(string $price, int $quantity): Listing
    {
        return Listing::query()->create([
            'seller_id' => $this->seller->getKey(),
            'category_id' => $this->category->getKey(),
            'name' => 'Student book',
            'description' => 'A used campus book.',
            'price' => $price,
            'available_quantity' => $quantity,
            'item_condition' => 'good',
            'status' => 'available',
        ]);
    }

    private function startCheckout(Listing $listing): Order
    {
        $this->actingAs($this->buyer, 'web');
        $this->postJson('/api/cart/items', [
            'listing_id' => $listing->getKey(),
            'quantity' => 2,
        ])->assertCreated();

        Http::fake([
            'api.xendit.co/sessions' => Http::response([
                'payment_session_id' => 'ps-test-100',
                'payment_link_url' => 'https://dev.xen.to/test-checkout',
            ], 201),
        ]);

        $response = $this->postJson('/api/orders')->assertCreated();

        return Order::query()->where('order_number', $response->json('data.order_number'))->firstOrFail();
    }
}
