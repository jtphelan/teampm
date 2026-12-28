<?php

namespace App\Mcp\Tools;

use App\Actions\Notebooks\CreateNotebook;
use App\Enums\AttachmentAudience;
use App\Mcp\Presenters\NotebookPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-notebook')]
#[Description('Add a notebook (a shared note or document) to a project. The audience decides who can read it: admins (the default, staff only), client, subcontractor or both. Confirm with the user before sharing a notebook with clients or subcontractors.')]
class CreateNotebookTool extends TeamPmTool
{
    public function handle(Request $request, CreateNotebook $createNotebook, NotebookPresenter $notebooks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
            'title' => ['required', 'string'],
            'body' => ['nullable', 'string'],
            'audience' => ['nullable', 'string'],
        ]);

        $project = $this->findProject($actor, $validated['project_id']);

        $notebook = $createNotebook->handle($actor, $project, [
            'title' => $validated['title'],
            'body' => $this->markdownToHtml($validated['body'] ?? null),
            'audience' => $validated['audience'] ?? AttachmentAudience::AdminsOnly->value,
        ]);

        return Response::structured(['notebook' => $notebooks->summary($notebook, $actor)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('The project to add the notebook to.')->required(),
            'title' => $schema->string()->max(255)->description('The notebook title.')->required(),
            'body' => $schema->string()->description('The notebook body, in Markdown.'),
            'audience' => $schema->string()->enum(array_map(fn (AttachmentAudience $audience): string => $audience->value, AttachmentAudience::cases()))->description('Who can read it: admins (the default), client, subcontractor or both.'),
        ];
    }
}
