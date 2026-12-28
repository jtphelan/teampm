<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property int|null $owner_id
 * @property string $name
 * @property string|null $description
 * @property bool $accepts_submissions
 * @property string|null $submission_slug
 * @property int|null $intake_task_list_id
 * @property list<string>|null $submission_domains
 * @property string|null $submission_api_key_hash
 * @property string|null $submission_api_key_hint
 * @property Carbon|null $submission_api_key_created_at
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read User|null $owner
 * @property-read TaskList|null $intakeList
 * @property-read Collection<int, User> $members
 * @property-read Collection<int, TaskList> $taskLists
 * @property-read Collection<int, Task> $tasks
 */
#[Fillable(['company_id', 'owner_id', 'name', 'description'])]
#[Hidden(['submission_api_key_hash'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'accepts_submissions' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'accepts_submissions' => 'boolean',
            'submission_domains' => 'array',
            'submission_api_key_created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * The admin notified by default about activity on this project.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('starred_at')
            ->withTimestamps();
    }

    /**
     * @return HasMany<TaskList, $this>
     */
    public function taskLists(): HasMany
    {
        return $this->hasMany(TaskList::class)->orderBy('position');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * The list that tasks sent in through the public form or API are added to.
     *
     * @return BelongsTo<TaskList, $this>
     */
    public function intakeList(): BelongsTo
    {
        return $this->belongsTo(TaskList::class, 'intake_task_list_id');
    }

    /**
     * @return HasMany<Notebook, $this>
     */
    public function notebooks(): HasMany
    {
        return $this->hasMany(Notebook::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Whether the public form and API take submissions right now: switched on, not archived, and with an intake list
     * that clients can see (a client's task in a list hidden from clients would be invisible to its own creator).
     */
    public function acceptsSubmissions(): bool
    {
        if (! $this->accepts_submissions || $this->isArchived() || $this->submission_slug === null) {
            return false;
        }

        $list = $this->intakeList;

        return $list instanceof TaskList
            && $list->project_id === $this->getKey()
            && ! $list->hidden_from_clients;
    }

    /**
     * The email domains approved for public submissions, lowercased.
     *
     * @return list<string>
     */
    public function submissionDomains(): array
    {
        return $this->submission_domains ?? [];
    }

    /**
     * The public form's address, when the project has a slug.
     */
    public function submissionUrl(): ?string
    {
        return $this->submission_slug === null ? null : route('submissions.create', $this->submission_slug);
    }

    /**
     * Limit the query to projects the user may view: admins see all, everyone else sees projects they belong to.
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

        if ($user->isAdmin()) {
            return;
        }

        $query->whereHas('members', fn (Builder $members) => $members->whereKey($user->getKey()));
    }
}
