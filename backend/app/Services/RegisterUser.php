<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RegisterUser
{
    /**
     * @param  array{name: string, username: string, email: string, password: string}  $attributes
     */
    public function handle(array $attributes): User
    {
        return DB::transaction(function () use ($attributes): User {
            $user = User::create([
                'name' => $attributes['name'],
                'username' => $attributes['username'],
                'email' => $attributes['email'],
                'password' => $attributes['password'],
            ]);

            $buyerRole = Role::where('slug', 'buyer')->firstOrFail();

            $user->roles()->attach($buyerRole->getKey());

            return $user;
        });
    }
}
