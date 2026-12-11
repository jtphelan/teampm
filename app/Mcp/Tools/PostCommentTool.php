<?php

namespace App\Mcp\Tools;

use App\Actions\Comments\NotifiableUsers;
use App\Actions\Comments\PostComment;
use App\Enums\CommentSource;
use App\Enums\Side;
use App\Mcp\Presenters\CommentPresenter;
use App\Mcp\Presenters\PersonPresenter;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('post-comment')]
#[Description('Post a comment on the Client side (clients and admins see it) or the Subcontractor side (subcontractors and admins see it) of a task. The people notified get it by email, so confirm the wording and side with the user before posting unless they told you to go ahead. By default it notifies the same people the app preselects (the assignees, the project owner and the person who requested the task, on that side). @Full Name mentions notify that person too. With transfer_from_comment_id it posts an edited copy of a comment from the other side, e.g. a client request rewritten as a brief for the subcontractor.')]
class PostCommentTool extends TeamPmTool
{
    public function handle(
        Request $request,
        PostComment $postComment,
        NotifiableUsers $notifiableUsers,
        CommentPresenter $comments,
        PersonPresenter $people,
    ): ResponseFactory {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'side' => ['required', Rule::enum(Side::class)],
            'body' => ['required', 'string', 'max:50000'],
            'notify_user_ids' => ['nullable', 'array', 'max:50'],
            'notify_user_ids.*' => ['integer'],
            'transfer_from_comment_id' => ['nullable', 'integer'],
            'copy_attachment_ids' => ['nullable', 'array', 'max:20'],
            'copy_attachment_ids.*' => ['integer'],
        ]);

        $task = $this->findTask($actor, $validated['task_id']);
        $side = Side::from($validated['side']);

        $transferredFrom = isset($validated['transfer_from_comment_id'])
            ? $this->findComment($actor, $validated['transfer_from_comment_id'], 'transfer_from_comment_id')
            : null;

        $notifyUserIds = isset($validated['notify_user_ids'])
            ? $validated['notify_user_ids']
            : $notifiableUsers->defaultsFor($task, $side, $actor)->modelKeys();

        $comment = $postComment->handle(
            author: $actor,
            task: $task,
            side: $side,
            html: $this->markdownToHtml($validated['body']) ?? '',
            notifyUserIds: $notifyUserIds,
            source: CommentSource::Web,
            transferredFrom: $transferredFrom,
            copyAttachmentIds: $validated['copy_attachment_ids'] ?? [],
        );

        $comment->load([...CommentPresenter::relations(), 'recipients']);

        return Response::structured([
            'comment' => $comments->present($comment, $actor),
            'notified' => $comment->recipients
                ->map(fn (User $recipient): array => $people->present($recipient, $actor))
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
            'task_id' => $schema->integer()->description('The task to comment on.')->required(),
            'side' => $schema->string()->enum(['client', 'subcontractor'])->description('Which side of the task the comment goes on.')->required(),
            'body' => $schema->string()->description('The comment, in Markdown.')->required(),
            'notify_user_ids' => $schema->array()->items($schema->integer())->description('Who to email. Omit for the app\'s default people; pass [] to notify no one. Everyone must be able to see that side.'),
            'transfer_from_comment_id' => $schema->integer()->description('The id of a comment on the other side of this task that this comment is an edited copy of (from get-task).'),
            'copy_attachment_ids' => $schema->array()->items($schema->integer())->description('Files of the transferred comment to copy across (ids from get-task).'),
        ];
    }
}
