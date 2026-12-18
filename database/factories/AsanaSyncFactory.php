<?php

namespace Database\Factories;

use App\Models\AsanaSync;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AsanaSync>
 */
class AsanaSyncFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'user_id' => User::factory(),
            'dry_run' => false,
            'status' => 'queued',
            'options' => ['archived' => true, 'skip' => []],
        ];
    }

    public function dryRun(): static
    {
        return $this->state(['dry_run' => true]);
    }

    /**
     * A run stopped part-way: the first of two projects done, half of the second one's tasks read.
     */
    public function stoppedHalfway(): static
    {
        return $this->state([
            'status' => 'cancelled',
            'projects' => [['gid' => 'P0', 'name' => 'Done already', 'archived' => false], ['gid' => 'P1', 'name' => 'Bug Tracking', 'archived' => false]],
            'project_index' => 1,
            'task_index' => 1,
            'task_count' => 2,
        ]);
    }
}
