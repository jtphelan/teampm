<?php

namespace App\Actions\TaskLists\Concerns;

use Illuminate\Support\Arr;

/**
 * Validation and normalization shared by the actions that write task list fields.
 */
trait InteractsWithTaskListFields
{
    /**
     * The task list fields an admin may write.
     *
     * @var list<string>
     */
    private const array TASK_LIST_FIELDS = ['name', 'description', 'hidden_from_clients', 'hidden_from_subcontractors'];

    /**
     * The validation rules for the given task list fields.
     *
     * @param  list<string>  $fields
     * @return array<string, list<string>>
     */
    protected function taskListFieldRules(array $fields): array
    {
        return Arr::only([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'hidden_from_clients' => ['required', 'boolean'],
            'hidden_from_subcontractors' => ['required', 'boolean'],
        ], $fields);
    }

    /**
     * Turn a validated input value into the value stored on the list. The name is trimmed and a blank description
     * is stored as null.
     */
    protected function normalizeTaskListValue(string $field, mixed $value): mixed
    {
        return match ($field) {
            'name' => trim(is_string($value) ? $value : ''),
            'description' => is_string($value) && trim($value) !== '' ? trim($value) : null,
            'hidden_from_clients', 'hidden_from_subcontractors' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => $value,
        };
    }
}
