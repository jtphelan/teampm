<?php

namespace App\Models;

use App\Enums\InboundEmailStatus;
use Database\Factories\InboundEmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $postmark_message_id
 * @property string|null $message_id_header
 * @property string $from_email
 * @property string $recipient
 * @property string|null $subject
 * @property string $payload_path
 * @property InboundEmailStatus $status
 * @property string|null $rejection_reason
 * @property int|null $user_id
 * @property int|null $task_id
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read Task|null $task
 * @property-read Comment|null $comment
 */
#[Fillable(['postmark_message_id', 'message_id_header', 'from_email', 'recipient', 'subject', 'payload_path'])]
class InboundEmail extends Model
{
    /** @use HasFactory<InboundEmailFactory> */
    use HasFactory, MassPrunable;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InboundEmailStatus::class,
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return HasOne<Comment, $this>
     */
    public function comment(): HasOne
    {
        return $this->hasOne(Comment::class);
    }

    /**
     * Inbound emails are kept for 90 days.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<=', now()->subDays(90));
    }
}
