<?php

namespace Database\Factories;

use App\Enums\InboundEmailStatus;
use App\Models\InboundEmail;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InboundEmail>
 */
class InboundEmailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $messageId = Str::uuid()->toString();

        return [
            'postmark_message_id' => $messageId,
            'message_id_header' => '<'.$messageId.'@mail.example.com>',
            'from_email' => fake()->safeEmail(),
            'recipient' => fake()->safeEmail(),
            'subject' => fake()->sentence(),
            'payload_path' => 'inbound/'.$messageId.'.json',
            'status' => InboundEmailStatus::Pending,
            'rejection_reason' => null,
            'user_id' => null,
            'task_id' => null,
            'processed_at' => null,
        ];
    }

    /**
     * Indicate that the email was processed into a comment.
     */
    public function processed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => InboundEmailStatus::Processed,
            'processed_at' => now(),
        ]);
    }

    /**
     * Indicate that the email was rejected for the given reason.
     */
    public function rejected(string $reason = 'side_not_allowed'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => InboundEmailStatus::Rejected,
            'rejection_reason' => $reason,
            'processed_at' => now(),
        ]);
    }
}
