<?php

namespace Database\Factories;

use App\Enums\AttachmentAudience;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Notebook>
 */
class NotebookFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = fake()->paragraph();

        return [
            'project_id' => Project::factory(),
            'title' => fake()->sentence(3),
            'body' => '<p>'.e($text).'</p>',
            'body_text' => $text,
            'audience' => AttachmentAudience::Both,
            'author_id' => User::factory()->admin(),
            'updated_by_id' => null,
        ];
    }

    /**
     * Indicate who may read the notebook.
     */
    public function forAudience(AttachmentAudience $audience): static
    {
        return $this->state(fn (array $attributes) => [
            'audience' => $audience,
        ]);
    }

    /**
     * Indicate that only admins may read the notebook.
     */
    public function adminsOnly(): static
    {
        return $this->forAudience(AttachmentAudience::AdminsOnly);
    }
}
