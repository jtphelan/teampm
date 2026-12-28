<?php

namespace App\Actions\Notebooks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Notebooks\Concerns\InteractsWithNotebookFields;
use App\Actions\SanitizeHtml;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateNotebook
{
    use InteractsWithNotebookFields;

    public function __construct(private SanitizeHtml $sanitizeHtml, private RecordActivity $recordActivity) {}

    /**
     * Create a notebook in the project for an audience. The body is sanitized like every other rich text.
     *
     * @param  array<string, mixed>  $data  title, body (HTML) and audience
     *
     * @throws AuthorizationException when the actor may not write notebooks in the project (admins only)
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, Project $project, array $data): Notebook
    {
        Gate::forUser($actor)->authorize('create', [Notebook::class, $project]);

        /** @var array{title: string, body?: string|null, audience: string} $validated */
        $validated = Validator::make(Arr::only($data, self::NOTEBOOK_FIELDS), $this->notebookRules())->validate();
        $attributes = $this->notebookAttributes($validated);

        $notebook = new Notebook(Arr::except($attributes, 'audience'));
        $notebook->forceFill([
            'project_id' => $project->getKey(),
            'audience' => $attributes['audience'],
            'author_id' => $actor->getKey(),
        ]);

        DB::transaction(function () use ($actor, $notebook): void {
            $notebook->save();

            $this->recordActivity->notebookCreated($actor, $notebook);
        });

        return $notebook;
    }
}
