<?php

namespace App\Mcp\Tools;

use App\Actions\Dashboard\DueDateWindow;
use App\Actions\Dashboard\NotifiedComments;
use App\Actions\Dashboard\ReviewQueues;
use App\Mcp\Presenters\CommentPresenter;
use App\Mcp\Presenters\TaskPresenter;
use App\Models\Comment;
use App\Models\Task;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('inbox')]
#[Description('What needs your attention: the latest comments you were notified about (client and subcontractor replies, newest first), requests from clients or subcontractors from the last 30 days that are still hidden from the other side and need triage, and tasks waiting in QA.')]
#[IsReadOnly]
class InboxTool extends TeamPmTool
{
    public const int QUEUE_LIMIT = 25;

    public function handle(
        Request $request,
        NotifiedComments $notifiedComments,
        ReviewQueues $reviewQueues,
        CommentPresenter $comments,
        TaskPresenter $tasks,
    ): ResponseFactory {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $window = DueDateWindow::for($actor);
        $notified = $notifiedComments->latest($actor, (int) ($validated['limit'] ?? 20))->load('attachments');
        $summaries = fn (Task $task): array => $tasks->summary($task, $actor, $window);

        return Response::structured([
            'notified_comments' => $notified->map(fn (Comment $comment): array => [
                ...$comments->present($comment, $actor),
                'read' => $comment->getAttribute('notification_read_at') !== null,
                'task' => [
                    'id' => $comment->task->id,
                    'title' => $comment->task->title,
                    'project' => $comment->task->project->name,
                    'url' => TaskPresenter::url($comment->task),
                ],
            ])->values()->all(),
            'needs_triage' => $reviewQueues->needsTriage($actor)
                ->with(TaskPresenter::relations())
                ->limit(self::QUEUE_LIMIT)
                ->get()
                ->map($summaries)
                ->values()
                ->all(),
            'in_qa' => $reviewQueues->inQualityAssurance($actor)
                ->with(TaskPresenter::relations())
                ->limit(self::QUEUE_LIMIT)
                ->get()
                ->map($summaries)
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
            'limit' => $schema->integer()->min(1)->max(50)->description('How many notified comments to return. Defaults to 20.'),
        ];
    }
}
