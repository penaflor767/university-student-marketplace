<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(<<<'SQL'
                ALTER TABLE orders
                    DROP CONSTRAINT orders_status_allowed_check,
                    ADD CONSTRAINT orders_status_allowed_check
                        CHECK (status IN ('pending', 'paid', 'expired', 'failed', 'simulated', 'cancelled'))
                SQL);
        }
    }

    public function down(): void
    {
        DB::table('orders')
            ->where('status', 'cancelled')
            ->update(['status' => 'expired']);

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement(<<<'SQL'
                ALTER TABLE orders
                    DROP CONSTRAINT orders_status_allowed_check,
                    ADD CONSTRAINT orders_status_allowed_check
                        CHECK (status IN ('pending', 'paid', 'expired', 'failed', 'simulated'))
                SQL);
        }
    }
};
