<?php

namespace App\Models;

use App\Enums\AttachmentAudience;
use Database\Factories\NotebookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A project notebook: a titled rich-text page for one audience (a side, both sides, or admins only).
 *
 * @property int $id
 * @property int $project_id
 * @property string $title
 * @property string $body
 * @property string $body_text
 * @property AttachmentAudience $audience
 * @property int $author_id
 * @property int|null $updated_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Project $project
 * @property-read User $author
 * @property-read User|null $updatedBy
 */
#[Fillable(['title', 'body', 'body_text'])]
class Notebook extends Model
{
    /** @use HasFactory<NotebookFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => AttachmentAudience::class,
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    /**
     * Limit the query to notebooks in projects the user may view, with an audience the user belongs to.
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
            ->whereIn($query->qualifyColumn('project_id'), Project::query()->visibleTo($user)->select('projects.id'))
            ->whereIn(
                $query->qualifyColumn('audience'),
                array_map(fn (AttachmentAudience $audience): string => $audience->value, AttachmentAudience::visibleTo($user)),
            );
    }
}
