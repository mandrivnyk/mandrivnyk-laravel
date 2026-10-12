<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * P-07, P-249: a user with admin panel access, i.e. one whose role holds powers. The role is
     * `catalogue_only`, whose one power (catalogue) owns no screen yet, so this user is in the panel
     * and sees what every panel user sees, as the old bare pass did. Name kept for the tests.
     */
    public function staff(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'catalogue_only',
        ]);
    }

    /**
     * P-67: panel access plus the role that sees clients and orders.
     */
    public function fullAccess(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::FullAccess,
        ]);
    }
}
