<?php

namespace App\Mcp\Tools;

use App\Actions\Admin\Tags\CreateTag;
use App\Actions\Admin\Tags\TagPalette;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-tag')]
#[Description('Create a tag. Tags are shared by every project, so check list-tags first; a name that already exists is rejected. Add it to tasks with update-task or create-task.')]
class CreateTagTool extends TeamPmTool
{
    public function handle(Request $request, CreateTag $createTag): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'name' => ['required', 'string'],
            'color' => ['nullable', 'string'],
        ]);

        $tag = $createTag->handle($actor, [
            'name' => trim($validated['name']),
            'color' => $validated['color'] ?? 'zinc',
        ]);

        return Response::structured([
            'tag' => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(50)->description('The tag name, unique across TeamPM.')->required(),
            'color' => $schema->string()->enum(TagPalette::COLORS)->description('The badge color. Defaults to zinc (grey).'),
        ];
    }
}
