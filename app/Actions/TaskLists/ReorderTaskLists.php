<?php

namespace App\Actions\TaskLists;

use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReorderTaskLists
{
    /**
     * Move a list to a zero-based position among its project's lists, renumbering them 0, 1, 2… A position past the
     * end puts the list last.
     *
     * @throws AuthorizationException when the actor may not view the list (404) or reorder the project's lists (403)
     */
    public function handle(User $actor, TaskList $list, int $position): void
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $list);
        $gate->authorize('reorder', [TaskList::class, $list->loadMissing('project')->project]);

        DB::transaction(function () use ($list, &$position): void {
            $order = TaskList::query()
                ->where('project_id', $list->project_id)
                ->whereKeyNot($list->getKey())
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(intval(...))
                ->all();

            $position = max(0, min($position, count($order)));
            array_splice($order, $position, 0, [$list->getKey()]);

            foreach ($order as $index => $listId) {
                TaskList::query()->toBase()
                    ->where('id', $listId)
                    ->where('position', '!=', $index)
                    ->update(['position' => $index]);
            }
        });

        $list->position = $position;
        $list->syncOriginalAttribute('position');
    }
}
