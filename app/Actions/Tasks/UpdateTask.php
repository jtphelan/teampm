<?php

namespace App\Actions\Tasks;

use App\Actions\SanitizeHtml;
use App\Actions\Tasks\Concerns\InteractsWithTaskFields;
use App\Enums\TaskStatus;
use App\Events\TaskUpdated;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateTask
{
    use InteractsWithTaskFields;

    /**
     * The fields this action changes. Assignees, tags and position have their own actions.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'title',
        'client_description',
        'subcontractor_description',
        'status',
        'priority',
        'due_on',
        'estimated_minutes',
        'hidden_from_clients',
        'hidden_from_subcontractors',
        'task_list_id',
    ];

    /**
     * The changes after which assignees who can no longer view the task are unassigned.
     *
     * @var list<string>
     */
    private const array VISIBILITY_FIELDS = ['hidden_from_clients', 'hidden_from_subcontractors', 'task_list_id'];

    public function __construct(private SanitizeHtml $sanitizeHtml) {}

    /**
     * Change task fields, returning each field that actually changed with its previous and new value. Every field
     * must be one the actor may change; a single disallowed field rejects the whole update.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, array{from: mixed, to: mixed}>
     *
     * @throws AuthorizationException when the actor may not view the task (404) or change one of the fields (403)
     * @throws ValidationException when a value is invalid
     */
    public function handle(User $actor, Task $task, array $changes): array
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $task);

        foreach (array_keys($changes) as $field) {
            $gate->authorize('updateField', [$task, $field]);

            if (! in_array($field, self::FIELDS, true)) {
                throw new AuthorizationException(__('This field can’t be changed here.'));
            }
        }

        $validated = Validator::make($changes, $this->taskFieldRules(array_keys($changes)))->validate();

        $values = [];

        foreach ($validated as $field => $value) {
            $values[$field] = $this->normalizeTaskValue($field, $value);
        }

        if (($values['status'] ?? null) instanceof TaskStatus) {
            $gate->authorize('updateStatus', [$task, $values['status']]);
        }

        if (array_key_exists('hidden_from_clients', $values) || array_key_exists('hidden_from_subcontractors', $values)) {
            $gate->authorize('setHiddenFlags', $task);
        }

        $toList = isset($values['task_list_id']) ? $this->listInSameProject($actor, $task, $values['task_list_id']) : null;

        $diff = $this->diff($task, $values);

        if ($diff === []) {
            return [];
        }

        DB::transaction(function () use ($task, $diff, $toList): void {
            foreach ($diff as $field => $change) {
                $task->setAttribute($field, $change['to']);
            }

            if (isset($diff['status'])) {
                $task->forceFill(['completed_at' => $diff['status']['to'] === TaskStatus::Completed ? now() : null]);
            }

            if (isset($diff['task_list_id']) && $toList !== null) {
                $last = Task::query()->where('task_list_id', $toList->getKey())->max('position');

                $task->taskList()->associate($toList);
                $task->position = $last === null ? 0 : (int) $last + 1;
            }

            $task->save();

            if (array_intersect(array_keys($diff), self::VISIBILITY_FIELDS) !== []) {
                $this->unassignUsersWhoCanNoLongerView($task);
            }
        });

        TaskUpdated::dispatch($task, $actor, $diff);

        return $diff;
    }

    /**
     * @throws ValidationException when the list is not in the task's project
     * @throws AuthorizationException when the actor may not view the list
     */
    private function listInSameProject(User $actor, Task $task, int $listId): TaskList
    {
        $list = TaskList::query()->where('project_id', $task->project_id)->find($listId);

        if (! $list instanceof TaskList) {
            throw ValidationException::withMessages([
                'task_list_id' => __('Choose a list in the task’s project.'),
            ]);
        }

        Gate::forUser($actor)->authorize('view', $list);

        return $list;
    }

    /**
     * The fields whose new value differs from the task's current value.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(Task $task, array $values): array
    {
        $diff = [];

        foreach ($values as $field => $value) {
            $current = $field === 'task_list_id' ? (int) $task->task_list_id : $task->getAttribute($field);

            if (! $this->isSameValue($current, $value)) {
                $diff[$field] = ['from' => $current, 'to' => $value];
            }
        }

        return $diff;
    }

    /**
     * Dates are compared by day; everything else (strings, integers, booleans, enum cases) by identity.
     */
    private function isSameValue(mixed $current, mixed $value): bool
    {
        if (! $current instanceof DateTimeInterface && ! $value instanceof DateTimeInterface) {
            return $current === $value;
        }

        $day = fn (mixed $date): ?string => $date instanceof DateTimeInterface ? $date->format('Y-m-d') : null;

        return $day($current) === $day($value);
    }

    /**
     * Assignees must always be able to view the task; drop the ones a visibility change has hidden it from.
     */
    private function unassignUsersWhoCanNoLongerView(Task $task): void
    {
        $hiddenFrom = $task->assignees()
            ->get()
            ->reject(fn (User $assignee): bool => Gate::forUser($assignee)->allows('view', $task));

        if ($hiddenFrom->isNotEmpty()) {
            $task->assignees()->detach($hiddenFrom->modelKeys());
        }
    }
}
