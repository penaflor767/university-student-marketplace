<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('username', 20)->nullable();
        });

        DB::table('users')
            ->whereNull('username')
            ->chunkById(500, function ($users): void {
                foreach ($users as $user) {
                    // This stable, ID-derived placeholder follows the public username pattern.
                    $username = 'u'.str_pad((string) $user->id, 2, '0', STR_PAD_LEFT);

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['username' => $username]);
                }
            });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('username', 20)->nullable(false)->change();
        });

        DB::statement('CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_username_lower_unique');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('username');
        });
    }
};
