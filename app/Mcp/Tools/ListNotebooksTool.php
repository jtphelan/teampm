<?php

namespace App\Mcp\Tools;

use App\Mcp\Presenters\NotebookPresenter;
use App\Models\Notebook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-notebooks')]
#[Description('List a project\'s notebooks (shared notes and documents), most recently updated first, with who can read each one: admins, client, subcontractor or both. Read one with get-notebook.')]
#[IsReadOnly]
class ListNotebooksTool extends TeamPmTool
{
    public function handle(Request $request, NotebookPresenter $notebooks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
        ]);

        $project = $this->findProject($actor, $validated['project_id']);

        return Response::structured([
            'notebooks' => Notebook::query()
                ->visibleTo($actor)
                ->whereBelongsTo($project)
                ->with(NotebookPresenter::relations())
                ->latest('updated_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Notebook $notebook): array => $notebooks->summary($notebook, $actor))
                ->values()
                ->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('The project.')->required(),
        ];
    }
}
