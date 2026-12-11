<?php

namespace App\Mcp\Tools;

use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

/**
 * The base of every TeamPM MCP tool. Tools only register for active admins (the route's EnsureMcpAccess middleware
 * checks the same), load every record through its visibleTo scope, and leave authorization, validation, activity
 * and notifications to the actions they call, exactly as the UI does.
 */
abstract class TeamPmTool extends Tool
{
    /**
     * Only active admins see and may call the tools.
     */
    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->isActive() && $user->isAdmin();
    }

    /**
     * The signed-in user the tool acts as.
     *
     * @throws AuthenticationException when no user is signed in
     */
    protected function actor(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }

    /**
     * @throws ValidationException when the actor can't see the task
     */
    protected function findTask(User $actor, mixed $id, string $field = 'task_id'): Task
    {
        return $this->findVisible(Task::query()->visibleTo($actor), $id, $field, __('task'));
    }

    /**
     * @throws ValidationException when the actor can't see the project
     */
    protected function findProject(User $actor, mixed $id, string $field = 'project_id'): Project
    {
        return $this->findVisible(Project::query()->visibleTo($actor), $id, $field, __('project'));
    }

    /**
     * @throws ValidationException when the actor can't see the list
     */
    protected function findList(User $actor, mixed $id, string $field = 'task_list_id'): TaskList
    {
        return $this->findVisible(TaskList::query()->visibleTo($actor), $id, $field, __('task list'));
    }

    /**
     * @throws ValidationException when the actor can't see the comment
     */
    protected function findComment(User $actor, mixed $id, string $field = 'comment_id'): Comment
    {
        return $this->findVisible(Comment::query()->visibleTo($actor), $id, $field, __('comment'));
    }

    /**
     * @throws ValidationException when the actor can't see the notebook
     */
    protected function findNotebook(User $actor, mixed $id, string $field = 'notebook_id'): Notebook
    {
        return $this->findVisible(Notebook::query()->visibleTo($actor), $id, $field, __('notebook'));
    }

    /**
     * Markdown from Claude as HTML for the actions, which sanitize it with SanitizeHtml like editor HTML. Inline HTML is
     * kept so Claude can preserve the formatting of text it edits; the sanitizer drops anything outside its allowlist.
     */
    protected function markdownToHtml(?string $markdown): ?string
    {
        if ($markdown === null || trim($markdown) === '') {
            return null;
        }

        return trim(Str::markdown($markdown, ['html_input' => 'allow', 'allow_unsafe_links' => false]));
    }

    /**
     * The record with the id in the visible query, or a validation error on the field that names it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel
     *
     * @throws ValidationException when there is no such record the actor can see
     */
    private function findVisible(Builder $query, mixed $id, string $field, string $noun): Model
    {
        $record = is_numeric($id) ? $query->find((int) $id) : null;

        if ($record === null) {
            throw ValidationException::withMessages([
                $field => __('There is no :noun with id :id that you can see.', ['noun' => $noun, 'id' => is_scalar($id) ? (string) $id : '?']),
            ]);
        }

        return $record;
    }
}
