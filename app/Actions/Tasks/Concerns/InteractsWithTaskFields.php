<?php

namespace App\Actions\Tasks\Concerns;

use App\Actions\SanitizeHtml;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use DateTimeInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validation and normalization shared by the actions that write task fields.
 *
 * @property-read SanitizeHtml $sanitizeHtml
 */
trait InteractsWithTaskFields
{
    /**
     * The largest stored description, in bytes (a MySQL TEXT column).
     */
    private const int MAX_DESCRIPTION_BYTES = 65_535;

    /**
     * The validation rules for the given task fields.
     *
     * @param  list<string>  $fields
     * @return array<string, list<mixed>>
     */
    protected function taskFieldRules(array $fields): array
    {
        return Arr::only([
            'title' => ['required', 'string', 'max:255'],
            'client_description' => ['nullable', 'string'],
            'subcontractor_description' => ['nullable', 'string'],
            'status' => ['required', Rule::enum(TaskStatus::class)],
            'priority' => ['required', Rule::enum(TaskPriority::class)],
            'due_on' => ['nullable', 'date'],
            'estimated_minutes' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'hidden_from_clients' => ['required', 'boolean'],
            'hidden_from_subcontractors' => ['required', 'boolean'],
            'task_list_id' => ['required', 'integer'],
        ], $fields);
    }

    /**
     * Turn a validated input value into the value stored on the task. Descriptions are sanitized.
     *
     * @throws ValidationException when a sanitized description is too long to store
     */
    protected function normalizeTaskValue(string $field, mixed $value): mixed
    {
        $isBlank = $value === null || $value === '';

        return match ($field) {
            'title' => trim(is_string($value) ? $value : ''),
            'client_description', 'subcontractor_description' => $isBlank ? null : $this->sanitizeDescription($field, (string) $value),
            'status' => $value instanceof TaskStatus ? $value : TaskStatus::from((string) $value),
            'priority' => $value instanceof TaskPriority ? $value : TaskPriority::from((int) $value),
            'due_on' => match (true) {
                $isBlank => null,
                $value instanceof DateTimeInterface => Date::instance($value)->startOfDay(),
                default => Date::parse((string) $value)->startOfDay(),
            },
            'estimated_minutes' => $isBlank ? null : (int) $value,
            'hidden_from_clients', 'hidden_from_subcontractors' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'task_list_id' => (int) $value,
            default => $value,
        };
    }

    /**
     * Sanitize a description, storing an empty one as null.
     *
     * @throws ValidationException when the sanitized description is too long to store
     */
    private function sanitizeDescription(string $field, string $html): ?string
    {
        $sanitized = $this->sanitizeHtml->handle($html);

        if ($this->sanitizeHtml->toPlainText($sanitized) === '') {
            return null;
        }

        if (strlen($sanitized) > self::MAX_DESCRIPTION_BYTES) {
            throw ValidationException::withMessages([$field => __('The description is too long.')]);
        }

        return $sanitized;
    }
}
