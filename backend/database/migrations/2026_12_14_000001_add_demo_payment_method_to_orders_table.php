<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('payment_method', 50)->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE orders
                DROP CONSTRAINT orders_status_allowed_check,
                ADD CONSTRAINT orders_status_allowed_check
                    CHECK (status IN ('pending', 'paid', 'expired', 'failed', 'simulated'))
            SQL);
    }

    public function down(): void
    {
        DB::table('orders')
            ->where('status', 'simulated')
            ->update(['status' => 'failed']);

        DB::statement(<<<'SQL'
            ALTER TABLE orders
                DROP CONSTRAINT orders_status_allowed_check,
                ADD CONSTRAINT orders_status_allowed_check
                    CHECK (status IN ('pending', 'paid', 'expired', 'failed'))
            SQL);

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('payment_method');
        });
    }
};
