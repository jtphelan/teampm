<?php

namespace Database\Factories;

use App\Enums\CommentSource;
use App\Enums\Side;
use App\Models\Comment;
use App\Models\InboundEmail;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Comment>
 */
class CommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = fake()->sentence();

        return [
            'task_id' => Task::factory(),
            'author_id' => User::factory()->admin(),
            'side' => Side::Client,
            'body' => '<p>'.$text.'</p>',
            'body_text' => $text,
            'source' => CommentSource::Web,
            'inbound_email_id' => null,
            'transferred_from_id' => null,
            'edited_at' => null,
        ];
    }

    /**
     * Indicate that the comment is on the client side.
     */
    public function clientSide(): static
    {
        return $this->state(fn (array $attributes) => [
            'side' => Side::Client,
        ]);
    }

    /**
     * Indicate that the comment is on the subcontractor side.
     */
    public function subcontractorSide(): static
    {
        return $this->state(fn (array $attributes) => [
            'side' => Side::Subcontractor,
        ]);
    }

    /**
     * Indicate that the comment arrived as an email reply.
     */
    public function fromEmail(): static
    {
        return $this->state(fn (array $attributes) => [
            'source' => CommentSource::Email,
            'inbound_email_id' => InboundEmail::factory()->processed(),
        ]);
    }

    /**
     * Indicate that the comment was transferred from the given comment, landing on its opposite side.
     */
    public function transferredFrom(Comment $source): static
    {
        return $this->state(fn (array $attributes) => [
            'task_id' => $source->task_id,
            'side' => $source->side->opposite(),
            'transferred_from_id' => $source->id,
        ]);
    }
}
