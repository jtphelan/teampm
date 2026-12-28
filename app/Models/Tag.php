<?php

namespace App\Models;

use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $color
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Task> $tasks
 */
#[Fillable(['name', 'color'])]
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'color' => 'zinc',
    ];

    /**
     * @return BelongsToMany<Task, $this>
     */
    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class);
    }

    /**
     * Limit the query to the tags the user may put on a task: every tag for admins. Anyone else gets the tags on tasks
     * they can view and the tags on no task yet, never a tag that only tasks hidden from them (or trashed) carry,
     * because its name would give those tasks away.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usableBy(Builder $query, User $user): void
    {
        if (! $user->isActive()) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isAdmin()) {
            return;
        }

        $query->where(fn (Builder $tags) => $tags
            ->whereHas('tasks', fn (Builder $tasks) => $tasks->visibleTo($user))
            ->orWhereDoesntHave('tasks', fn (Builder $tasks) => $tasks->withTrashed()));
    }
}
