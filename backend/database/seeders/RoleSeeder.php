<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        DB::table('roles')->upsert(
            [
                [
                    'name' => 'Buyer',
                    'slug' => 'buyer',
                    'description' => 'Can browse listings and place orders.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'name' => 'Seller',
                    'slug' => 'seller',
                    'description' => 'Can create and manage marketplace listings.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'name' => 'Admin',
                    'slug' => 'admin',
                    'description' => 'Can administer users, roles, and marketplace content.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            ['slug'],
            ['name', 'description', 'updated_at'],
        );
    }
}
