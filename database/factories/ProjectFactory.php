<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Project;
use App\Models\TaskList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'owner_id' => null,
            'name' => rtrim(fake()->sentence(3), '.'),
            'description' => fake()->sentence(),
            'archived_at' => null,
        ];
    }

    /**
     * Indicate that the project takes public submissions from the given approved domains, into a new "Requests" list.
     *
     * @param  list<string>  $domains
     */
    public function acceptingSubmissions(array $domains = ['example.com']): static
    {
        return $this
            ->state(fn (array $attributes) => [
                'accepts_submissions' => true,
                'submission_slug' => fake()->unique()->slug(2),
                'submission_domains' => $domains,
            ])
            ->afterCreating(function (Project $project): void {
                $list = TaskList::factory()->for($project)->create(['name' => 'Requests']);

                $project->forceFill(['intake_task_list_id' => $list->getKey()])->save();
            });
    }

    /**
     * Indicate that the project has been archived.
     */
    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }
}
