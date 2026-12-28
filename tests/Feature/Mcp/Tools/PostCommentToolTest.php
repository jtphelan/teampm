<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\Side;
use App\Enums\UserType;
use App\Mcp\Tools\PostCommentTool;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\CommentPostedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class PostCommentToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, InteractsWithPolicies, RefreshDatabase;

    public function test_emails_the_default_people_on_that_side_when_no_recipients_are_given(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $client = $this->userOfType(UserType::Client, $project);
        $task->assignees()->attach([$subcontractor->id, $client->id]);
        Notification::fake();

        $response = $this->callTool($this->admin(), PostCommentTool::class, [
            'task_id' => $task->id,
            'side' => 'subcontractor',
            'body' => 'Please **check** the build',
        ]);

        $comment = Comment::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPaths([
            'comment.id' => $comment->id,
            'comment.side' => 'subcontractor',
            'comment.text' => 'Please check the build',
        ]);
        $this->assertSame(Side::Subcontractor, $comment->side);
        $this->assertSame('<p>Please <strong>check</strong> the build</p>', $comment->body);
        $this->assertEqualsCanonicalizing([$subcontractor->id, $owner->id], $comment->recipients()->pluck('users.id')->all());
        Notification::assertSentTo([$subcontractor, $owner], CommentPostedNotification::class);
        Notification::assertNotSentTo($client, CommentPostedNotification::class);
    }

    public function test_emails_no_one_for_an_empty_recipient_list(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $task->assignees()->attach($this->userOfType(UserType::Client, $project));
        Notification::fake();

        $response = $this->callTool($this->admin(), PostCommentTool::class, [
            'task_id' => $task->id,
            'side' => 'client',
            'body' => 'Internal note',
            'notify_user_ids' => [],
        ]);

        $response->assertOk();
        $response->assertStructuredContentPath('notified', []);
        Notification::assertNothingSent();
    }

    public function test_transfers_a_client_comment_to_the_subcontractor_side(): void
    {
        $task = Task::factory()->create();
        $original = Comment::factory()->for($task)->clientSide()->create();

        $response = $this->callTool($this->admin(), PostCommentTool::class, [
            'task_id' => $task->id,
            'side' => 'subcontractor',
            'body' => 'The client asks for a darker header.',
            'notify_user_ids' => [],
            'transfer_from_comment_id' => $original->id,
        ]);

        $response->assertOk();
        $response->assertStructuredContentPath('comment.transferred_from_comment_id', $original->id);
        $this->assertDatabaseHas('comments', ['task_id' => $task->id, 'side' => Side::Subcontractor->value, 'transferred_from_id' => $original->id]);
    }

    public function test_rejects_a_transfer_to_the_same_side(): void
    {
        $task = Task::factory()->create();
        $original = Comment::factory()->for($task)->clientSide()->create();

        $response = $this->callTool($this->admin(), PostCommentTool::class, [
            'task_id' => $task->id,
            'side' => 'client',
            'body' => 'Copy',
            'transfer_from_comment_id' => $original->id,
        ]);

        $response->assertHasErrors(['A comment can only be transferred to the other side of its own task.']);
        $this->assertDatabaseCount('comments', 1);
    }
}
