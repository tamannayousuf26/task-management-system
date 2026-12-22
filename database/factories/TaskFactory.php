<?php

namespace Database\Factories;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class TaskFactory extends Factory
{
    protected $model = Task::class;

    public function definition(): array
    {
        $type = fake()->randomElement(TaskType::cases());

        return [
            'user_id' => User::factory(),
            'type' => $type,
            'title' => fake()->sentence(4),
            'payload' => $this->payloadFor($type),
            'status' => TaskStatus::Pending,
            'priority' => fake()->randomElement(TaskPriority::cases()),
            'attempts' => 0,
            'max_attempts' => 3,
        ];
    }

    protected function payloadFor(TaskType $type): array
    {
        return match ($type) {
            TaskType::ReportGeneration => ['month' => now()->format('Y-m')],
            TaskType::BulkNotification => [
                'recipients' => [fake()->safeEmail(), fake()->safeEmail()],
                'message' => fake()->sentence(),
            ],
            TaskType::DataProcessing => ['records' => fake()->numberBetween(100, 10000)],
        };
    }

    public function pending(): static
    {
        return $this->state(fn () => ['status' => TaskStatus::Pending]);
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Processing,
            'started_at' => now(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Completed,
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
            'progress' => 100,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Failed,
            'started_at' => now()->subMinute(),
            'failed_at' => now(),
            'attempts' => 3,
            'error_message' => 'Simulated failure',
        ]);
    }
}
