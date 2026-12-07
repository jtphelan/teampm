<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateSubmissionSettings
{
    /**
     * Slugs that are never given to a project, so they can't be mistaken for other submission pages.
     *
     * @var list<string>
     */
    private const array RESERVED_SLUGS = ['confirm'];

    /**
     * Switch a project's public submissions on or off and set its form slug and intake list; fields left out keep
     * their value and other fields are ignored. Turning submissions on needs both a slug and an intake list, and the
     * list must be one clients can see.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     * @throws ValidationException when the input is invalid
     */
    public function handle(Project $project, array $data, User $actor): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $data = Arr::only($data, ['accepts_submissions', 'submission_slug', 'intake_task_list_id']);

        if (array_key_exists('submission_slug', $data)) {
            $slug = Str::lower(trim((string) $data['submission_slug']));
            $data['submission_slug'] = $slug === '' ? null : $slug;
        }

        if (array_key_exists('intake_task_list_id', $data) && blank($data['intake_task_list_id'])) {
            $data['intake_task_list_id'] = null;
        }

        $validated = Validator::make($data, [
            'accepts_submissions' => ['sometimes', 'boolean'],
            'submission_slug' => [
                'sometimes',
                'nullable',
                'string',
                'min:3',
                'max:60',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(self::RESERVED_SLUGS),
                Rule::unique('projects', 'submission_slug')->ignore($project->getKey()),
            ],
            'intake_task_list_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('task_lists', 'id')->where(fn (Builder $query) => $query
                    ->where('project_id', $project->getKey())
                    ->where('hidden_from_clients', false)),
            ],
        ], [
            'submission_slug.regex' => __('Use lowercase letters, numbers and single hyphens.'),
            'submission_slug.unique' => __('Another project already uses this address.'),
            'submission_slug.not_in' => __('This address is reserved. Choose another.'),
            'intake_task_list_id.exists' => __('Choose a list in this project that clients can see.'),
        ])->validate();

        if (array_key_exists('accepts_submissions', $validated)) {
            $project->accepts_submissions = filter_var($validated['accepts_submissions'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('submission_slug', $validated)) {
            $project->submission_slug = $validated['submission_slug'];
        }

        if (array_key_exists('intake_task_list_id', $validated)) {
            $project->intake_task_list_id = $validated['intake_task_list_id'] === null ? null : (int) $validated['intake_task_list_id'];
        }

        if ($project->accepts_submissions && ($project->submission_slug === null || $project->intake_task_list_id === null)) {
            throw ValidationException::withMessages([
                'accepts_submissions' => __('Choose an address and an intake list before turning on public requests.'),
            ]);
        }

        $project->save();

        return $project;
    }

    /**
     * A free slug based on the project's name, for pre-filling the form.
     */
    public function suggestedSlug(Project $project): string
    {
        $base = Str::limit(Str::slug($project->name), 50, '');
        $base = strlen($base) >= 3 && ! in_array($base, self::RESERVED_SLUGS, true) ? $base : 'project-'.$project->getKey();
        $slug = $base;

        for ($suffix = 2; Project::query()->where('submission_slug', $slug)->whereKeyNot($project->getKey())->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }
}
