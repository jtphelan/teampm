<?php

namespace App\Mcp\Presenters;

use App\Models\Notebook;
use App\Models\User;

/**
 * Notebooks for MCP tool output. Callers load notebooks through Notebook::visibleTo.
 */
class NotebookPresenter
{
    public function __construct(private PersonPresenter $people) {}

    /**
     * The relations summary() reads; eager-load them for lists.
     *
     * @return list<string>
     */
    public static function relations(): array
    {
        return ['author', 'updatedBy'];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(Notebook $notebook, User $viewer): array
    {
        $notebook->loadMissing(self::relations());

        return [
            'id' => $notebook->id,
            'project_id' => $notebook->project_id,
            'title' => $notebook->title,
            'audience' => $notebook->audience->value,
            'author' => $this->people->name($notebook->author, $viewer),
            'created_at' => $this->people->moment($notebook->created_at, $viewer),
            'updated_by' => $this->people->name($notebook->updatedBy, $viewer),
            'updated_at' => $this->people->moment($notebook->updated_at, $viewer),
            'url' => route('projects.notebooks.show', ['project' => $notebook->project_id, 'notebook' => $notebook->id]),
        ];
    }

    /**
     * The summary with the body as plain text and as its sanitized HTML.
     *
     * @return array<string, mixed>
     */
    public function detail(Notebook $notebook, User $viewer): array
    {
        return [
            ...$this->summary($notebook, $viewer),
            'text' => $notebook->body_text,
            'html' => $notebook->body,
        ];
    }
}
