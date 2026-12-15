<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Enums\UserAccessField;
use App\Models\User;
use App\Models\UserAccessChange;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserAccessChange>
 */
class UserAccessChangeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'field' => UserAccessField::Role,
            'old_value' => Role::Door->value,
            'new_value' => Role::Manager->value,
            'changed_by' => User::factory(),
        ];
    }
}
