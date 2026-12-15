<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('listings')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->timestampsTz();

            $table->unique(['user_id', 'listing_id']);
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('order_number')->unique();
            $table->foreignId('buyer_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->char('currency', 3);
            $table->decimal('total_amount', 10, 2);
            $table->string('xendit_payment_session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['buyer_id', 'status', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('listings')->restrictOnDelete();
            $table->string('listing_name', 200);
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->timestampsTz();

            $table->index(['order_id', 'listing_id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(<<<'SQL'
                ALTER TABLE cart_items
                    ADD CONSTRAINT cart_items_quantity_positive_check
                        CHECK (quantity > 0)
                SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE orders
                    ADD CONSTRAINT orders_status_allowed_check
                        CHECK (status IN ('pending', 'paid', 'expired', 'failed')),
                    ADD CONSTRAINT orders_total_amount_positive_check
                        CHECK (total_amount > 0)
                SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE order_items
                    ADD CONSTRAINT order_items_unit_price_nonnegative_check
                        CHECK (unit_price >= 0),
                    ADD CONSTRAINT order_items_quantity_positive_check
                        CHECK (quantity > 0)
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('cart_items');
    }
};
