<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        DB::table('categories')->upsert(
            [
                ['name' => 'Books & Supplies', 'slug' => 'books-supplies', 'description' => 'Textbooks and school supplies.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Electronics', 'slug' => 'electronics', 'description' => 'Devices and accessories.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Dorm & Home', 'slug' => 'dorm-home', 'description' => 'Useful items for dorms and student housing.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Handmade & Crafts', 'slug' => 'handmade-crafts', 'description' => 'Crochet, handmade flowers, art, and other crafts.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Bags & Accessories', 'slug' => 'bags-accessories', 'description' => 'Bags, wallets, jewelry, and accessories.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Food & Snacks', 'slug' => 'food-snacks', 'description' => 'Student-made food, snacks, and drinks.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Clothing', 'slug' => 'clothing', 'description' => 'Clothes, uniforms, shoes, and wearable items.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Food and Beverages', 'slug' => 'food-and-beverages', 'description' => 'Student-made meals, snacks, and drinks.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'School and Study Essentials', 'slug' => 'school-and-study-essentials', 'description' => 'Textbooks, notes, stationery, and study supplies.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Clothing and Thrifting', 'slug' => 'clothing-and-thrifting', 'description' => 'Secondhand clothing, uniforms, shoes, and accessories.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Digital Goods and Services', 'slug' => 'digital-goods-and-services', 'description' => 'Digital products and student-provided services.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Beauty & Personal Care', 'slug' => 'beauty-personal-care', 'description' => 'Beauty and personal care products.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Sports & Hobbies', 'slug' => 'sports-hobbies', 'description' => 'Sports equipment and hobby supplies.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'Other', 'slug' => 'other', 'description' => 'Other student marketplace finds.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ],
            ['slug'],
            ['name', 'description', 'is_active', 'updated_at'],
        );
    }
}
