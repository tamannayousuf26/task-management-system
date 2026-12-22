<?php

namespace Database\Seeders;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $demo = User::factory()->create([
            'name' => 'Demo User',
            'email' => 'demo@example.com',
            'password' => bcrypt('password'),
        ]);

        Task::factory()->count(5)->pending()->create(['user_id' => $demo->id]);
        Task::factory()->count(3)->processing()->create(['user_id' => $demo->id]);
        Task::factory()->count(8)->completed()->create(['user_id' => $demo->id]);
        Task::factory()->count(2)->failed()->create(['user_id' => $demo->id]);

        User::factory()->count(3)->create()->each(function (User $user) {
            Task::factory()->count(4)->create(['user_id' => $user->id]);
        });
    }
}
