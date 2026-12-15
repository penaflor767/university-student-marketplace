<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->integer('available_quantity');
            $table->string('item_condition', 20);
            $table->string('status', 20)->default('available');
            $table->timestampsTz();

            $table->index(['category_id', 'status', 'created_at']);
            $table->index(['seller_id', 'status', 'updated_at']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(<<<'SQL'
                ALTER TABLE listings
                    ADD CONSTRAINT listings_price_nonnegative_check
                        CHECK (price >= 0),
                    ADD CONSTRAINT listings_available_quantity_nonnegative_check
                        CHECK (available_quantity >= 0),
                    ADD CONSTRAINT listings_item_condition_allowed_check
                        CHECK (item_condition IN ('new', 'like_new', 'good', 'fair', 'poor')),
                    ADD CONSTRAINT listings_status_allowed_check
                        CHECK (status IN ('available', 'sold', 'inactive')),
                    ADD CONSTRAINT listings_available_requires_stock_check
                        CHECK (status <> 'available' OR available_quantity > 0)
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('listings');
    }
};
