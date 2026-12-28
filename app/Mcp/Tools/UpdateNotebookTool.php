<?php

namespace App\Mcp\Tools;

use App\Actions\Notebooks\UpdateNotebook;
use App\Enums\AttachmentAudience;
use App\Mcp\Presenters\NotebookPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update-notebook')]
#[Description('Change a notebook\'s title, body or audience. Fields you leave out keep their current value. A new body replaces the whole body, so start from get-notebook. Confirm with the user before sharing a notebook with clients or subcontractors.')]
#[IsIdempotent]
class UpdateNotebookTool extends TeamPmTool
{
    public function handle(Request $request, UpdateNotebook $updateNotebook, NotebookPresenter $notebooks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'notebook_id' => ['required', 'integer'],
            'title' => ['sometimes', 'string'],
            'body' => ['sometimes', 'nullable', 'string'],
            'audience' => ['sometimes', 'string'],
        ]);

        $notebook = $this->findNotebook($actor, $validated['notebook_id']);

        $notebook = $updateNotebook->handle($actor, $notebook, [
            'title' => $validated['title'] ?? $notebook->title,
            'body' => array_key_exists('body', $validated) ? $this->markdownToHtml($validated['body']) : $notebook->body,
            'audience' => $validated['audience'] ?? $notebook->audience->value,
        ]);

        return Response::structured(['notebook' => $notebooks->summary($notebook->refresh(), $actor)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'notebook_id' => $schema->integer()->description('The notebook to change.')->required(),
            'title' => $schema->string()->max(255)->description('The new title.'),
            'body' => $schema->string()->nullable()->description('The whole new body, in Markdown (HTML is kept). Null or "" empties it.'),
            'audience' => $schema->string()->enum(array_map(fn (AttachmentAudience $audience): string => $audience->value, AttachmentAudience::cases()))->description('Who can read it: admins, client, subcontractor or both.'),
        ];
    }
}
