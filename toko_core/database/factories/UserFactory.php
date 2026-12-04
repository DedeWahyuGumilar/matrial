<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'password_hash' => static::$password ??= Hash::make('password'),
            'pin_code_hash' => null,
            'role' => UserRole::KASIR,
            'is_active' => true,
        ];
    }

    public function owner(string $pin = '123456'): static
    {
        return $this->state(fn () => [
            'role' => UserRole::OWNER,
            'pin_code_hash' => Hash::make($pin),
        ]);
    }
}
