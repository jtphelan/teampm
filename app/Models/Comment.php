<?php

namespace App\Models;

use App\Enums\CommentSource;
use App\Enums\Side;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $task_id
 * @property int $author_id
 * @property Side $side
 * @property string $body
 * @property string $body_text
 * @property CommentSource $source
 * @property int|null $inbound_email_id
 * @property int|null $transferred_from_id
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Task $task
 * @property-read User $author
 * @property-read InboundEmail|null $inboundEmail
 * @property-read Comment|null $transferredFrom
 * @property-read Collection<int, Comment> $transfers
 * @property-read Collection<int, User> $recipients
 * @property-read Collection<int, Attachment> $attachments
 */
#[Fillable(['body', 'body_text'])]
class Comment extends Model
{
    /** @use HasFactory<CommentFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'source' => 'web',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'side' => Side::class,
            'source' => CommentSource::class,
            'edited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<InboundEmail, $this>
     */
    public function inboundEmail(): BelongsTo
    {
        return $this->belongsTo(InboundEmail::class);
    }

    /**
     * The comment on the other side this one was transferred from (admins only).
     *
     * @return BelongsTo<Comment, $this>
     */
    public function transferredFrom(): BelongsTo
    {
        return $this->belongsTo(Comment::class, 'transferred_from_id');
    }

    /**
     * Comments on the other side that were transferred from this one (admins only).
     *
     * @return HasMany<Comment, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(Comment::class, 'transferred_from_id');
    }

    /**
     * The users chosen to be notified, doubling as the in-app notification list.
     *
     * @return BelongsToMany<User, $this>
     */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'comment_recipients')
            ->withPivot('emailed_at', 'read_at')
            ->withTimestamps();
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * Limit the query to comments on tasks the user may view, on a side the user may see.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->isActive()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query
            ->whereIn($query->qualifyColumn('task_id'), Task::query()->visibleTo($user)->select('tasks.id'))
            ->whereIn($query->qualifyColumn('side'), array_map(fn (Side $side): string => $side->value, $user->visibleSides()));
    }
}
