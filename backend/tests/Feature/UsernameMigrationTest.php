<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UsernameMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_migration_backfills_existing_users_and_enforces_username_constraints(): void
    {
        DB::table('users')->insert([
            [
                'id' => 1,
                'name' => 'First Existing User',
                'email' => 'first-existing@example.test',
                'password' => 'existing-hash-1',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Second Existing User',
                'email' => 'second-existing@example.test',
                'password' => 'existing-hash-2',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 10,
                'name' => 'Tenth Existing User',
                'email' => 'tenth-existing@example.test',
                'password' => 'existing-hash-10',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 100,
                'name' => 'Hundredth Existing User',
                'email' => 'hundredth-existing@example.test',
                'password' => 'existing-hash-100',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 9223372036854775807,
                'name' => 'Largest Existing User ID',
                'email' => 'largest-id-existing@example.test',
                'password' => 'existing-hash-max',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $migration = require database_path('migrations/2026_12_02_000004_add_username_to_users_table.php');
        $migration->up();

        $this->assertSame('u01', DB::table('users')->where('id', 1)->value('username'));
        $this->assertSame('u02', DB::table('users')->where('id', 2)->value('username'));
        $this->assertSame('u10', DB::table('users')->where('id', 10)->value('username'));
        $this->assertSame('u100', DB::table('users')->where('id', 100)->value('username'));
        $this->assertSame('u9223372036854775807', DB::table('users')->where('id', 9223372036854775807)->value('username'));
        $this->assertSame('First Existing User', DB::table('users')->where('id', 1)->value('name'));
        $this->assertSame('existing-hash-1', DB::table('users')->where('id', 1)->value('password'));

        $duplicateRejected = false;

        try {
            DB::table('users')->insert([
                'id' => 20,
                'name' => 'Duplicate Username',
                'email' => 'duplicate-username@example.test',
                'password' => 'hash',
                'username' => 'U01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateRejected = true;
        }

        $this->assertTrue($duplicateRejected);

        $nullRejected = false;

        try {
            DB::table('users')->insert([
                'id' => 21,
                'name' => 'Missing Username',
                'email' => 'missing-username@example.test',
                'password' => 'hash',
                'username' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            $nullRejected = true;
        }

        $this->assertTrue($nullRejected);
        $this->assertSame(5, DB::table('users')->count());

        $migration->down();

        $this->assertFalse(Schema::hasColumn('users', 'username'));
        $this->assertSame(5, DB::table('users')->count());
    }
}
