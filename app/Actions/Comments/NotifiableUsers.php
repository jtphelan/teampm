<?php

namespace App\Actions\Comments;

use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

class NotifiableUsers
{
    /**
     * The active users who can see the given side of the task: every admin, plus the project's members on that side
     * from whom neither the task nor its list is hidden. Ordered by name.
     *
     * @return Collection<int, User>
     */
    public function for(Task $task, Side $side): Collection
    {
        $memberTypes = array_values(array_filter(
            UserType::cases(),
            fn (UserType $type): bool => $type !== UserType::Admin && in_array($side, $type->sides(), true),
        ));

        return User::query()
            ->whereNull('deactivated_at')
            ->where(function (Builder $query) use ($task, $memberTypes): void {
                $query
                    ->where('type', UserType::Admin)
                    ->orWhere(fn (Builder $members) => $members
                        ->whereIn('type', $memberTypes)
                        ->whereHas('projects', fn (Builder $projects) => $projects->whereKey($task->project_id)));
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('viewSide', [$task, $side]))
            ->values();
    }

    /**
     * The users the notify picker selects by default: the task's assignees, the project owner and, when a client or
     * subcontractor created the task, its creator, among those who can see the side, never including the author. The
     * creator is included so whoever asked for the task (such as a client who sent it through the public form) hears
     * about replies on their side; an admin creator already sees everything and isn't added.
     *
     * @return Collection<int, User>
     */
    public function defaultsFor(Task $task, Side $side, User $author): Collection
    {
        $defaultIds = $task->assignees()->pluck('users.id')->map(intval(...))->all();
        $defaultIds[] = $task->loadMissing('project')->project->owner_id;

        if (! $task->loadMissing('creator')->creator->isAdmin()) {
            $defaultIds[] = $task->creator_id;
        }

        return $this->for($task, $side)
            ->filter(fn (User $user): bool => ! $user->is($author) && in_array($user->id, $defaultIds, true))
            ->values();
    }
}
