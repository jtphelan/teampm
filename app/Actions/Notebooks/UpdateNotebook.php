<?php

namespace App\Actions\Notebooks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Notebooks\Concerns\InteractsWithNotebookFields;
use App\Actions\SanitizeHtml;
use App\Models\Notebook;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateNotebook
{
    use InteractsWithNotebookFields;

    public function __construct(private SanitizeHtml $sanitizeHtml, private RecordActivity $recordActivity) {}

    /**
     * Replace a notebook's title, body and audience, recording who changed it.
     *
     * @param  array<string, mixed>  $data  title, body (HTML) and audience
     *
     * @throws AuthorizationException when the actor may not edit the notebook (admins only)
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, Notebook $notebook, array $data): Notebook
    {
        Gate::forUser($actor)->authorize('update', $notebook);

        /** @var array{title: string, body?: string|null, audience: string} $validated */
        $validated = Validator::make(Arr::only($data, self::NOTEBOOK_FIELDS), $this->notebookRules())->validate();
        $attributes = $this->notebookAttributes($validated);

        $notebook->fill(Arr::except($attributes, 'audience'));
        $notebook->forceFill([
            'audience' => $attributes['audience'],
            'updated_by_id' => $actor->getKey(),
        ]);

        DB::transaction(function () use ($actor, $notebook): void {
            $changesContent = $notebook->isDirty(['title', 'body', 'audience']);

            $notebook->save();

            if ($changesContent) {
                $this->recordActivity->notebookUpdated($actor, $notebook);
            }
        });

        return $notebook;
    }
}
