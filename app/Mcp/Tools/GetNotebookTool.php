<?php

namespace App\Mcp\Tools;

use App\Mcp\Presenters\NotebookPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get-notebook')]
#[Description('Read one notebook: its title, audience and body, as plain text and as HTML. When editing the body with update-notebook, start from the HTML to keep its formatting.')]
#[IsReadOnly]
class GetNotebookTool extends TeamPmTool
{
    public function handle(Request $request, NotebookPresenter $notebooks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'notebook_id' => ['required', 'integer'],
        ]);

        return Response::structured($notebooks->detail($this->findNotebook($actor, $validated['notebook_id']), $actor));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'notebook_id' => $schema->integer()->description('The notebook, from list-notebooks.')->required(),
        ];
    }
}
