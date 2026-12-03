<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(6),
            'priority' => fake()->randomElement(['Low', 'Medium', 'High']),
            'status' => fake()->randomElement(['To Do', 'In Progress', 'Done']),
            'due_date' => fake()->dateTimeBetween('-1 month', '+1 month'),
            'user_id' => User::query()->inRandomOrder()->firstOrFail()->getKey(),
            'project_id' => Project::query()->inRandomOrder()->firstOrFail()->getKey(),
        ];
    }
}
