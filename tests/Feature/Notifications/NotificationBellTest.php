<?php

namespace Tests\Feature\Notifications;

use App\Enums\UserType;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class NotificationBellTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_lists_and_counts_only_notified_comments_still_visible_to_the_viewer(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $visibleTask = $this->task($project, 'Visible task title');
        $hiddenTask = $this->task($project, 'HIDDEN-TASK-TITLE', ['hidden_from_clients' => true]);
        $visible = $this->notifiedComment($client, $visibleTask, ['body_text' => 'Visible comment']);
        $this->notifiedComment($client, $hiddenTask);
        $this->notifiedComment($client, $this->task($project, 'TRASHED-COMMENT-TASK'))->delete();
        $this->notifiedComment($client, $this->task($project, 'OTHER-SIDE-TASK'), ['side' => 'subcontractor']);
        $this->notifiedComment(User::factory()->admin()->create(), $this->task($project, 'SOMEONE-ELSES-TASK'));

        $component = Livewire::actingAs($client)->test('notifications.bell');

        $component
            ->assertSee('Visible task title')
            ->assertDontSee('HIDDEN-TASK-TITLE')
            ->assertDontSee('TRASHED-COMMENT-TASK')
            ->assertDontSee('OTHER-SIDE-TASK')
            ->assertDontSee('SOMEONE-ELSES-TASK');
        $this->assertSame([$visible->id], $component->instance()->notifications->modelKeys());
        $this->assertSame(1, $component->instance()->unreadCount);
    }

    public function test_masks_authors_the_viewer_may_not_see(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $clientAuthor = User::factory()->client($project->company)->create(['name' => 'Casey Clientname']);
        $this->notifiedComment($sub, $this->task($project, 'Sub task'), ['side' => 'subcontractor', 'author_id' => $clientAuthor->id]);

        Livewire::actingAs($sub)
            ->test('notifications.bell')
            ->assertSee('Sub task')
            ->assertDontSee('Casey Clientname');
    }

    public function test_opening_a_notification_marks_it_read_and_goes_to_its_task(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = $this->task($project, 'Visible task title');
        $comment = $this->notifiedComment($client, $task);
        $notificationId = $this->notificationId($comment, $client);

        Livewire::actingAs($client)
            ->test('notifications.bell')
            ->call('open', $notificationId)
            ->assertRedirect(route('projects.tasks.show', [$project, $task]));

        $this->assertSame(now()->toDateTimeString(), (string) DB::table('comment_recipients')->where('id', $notificationId)->value('read_at'));
    }

    public function test_opening_someone_elses_or_a_hidden_notification_returns_404_and_marks_nothing(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $others = $this->notificationId($this->notifiedComment(User::factory()->admin()->create(), $this->task($project, 'Admin task')));
        $hidden = $this->notificationId($this->notifiedComment($client, $this->task($project, 'Hidden task', ['hidden_from_clients' => true])), $client);

        Livewire::actingAs($client)->test('notifications.bell')->call('open', $others)->assertNotFound();
        Livewire::actingAs($client)->test('notifications.bell')->call('open', $hidden)->assertNotFound();

        $this->assertSame(0, DB::table('comment_recipients')->whereNotNull('read_at')->count());
    }

    public function test_mark_all_read_marks_only_the_viewers_notifications(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $this->notifiedComment($client, $this->task($project, 'First'));
        $this->notifiedComment($client, $this->task($project, 'Second'));
        $this->notifiedComment($admin, $this->task($project, 'Admin only'));

        $component = Livewire::actingAs($client)->test('notifications.bell')->call('markAllRead');

        $this->assertSame(0, $component->instance()->unreadCount);
        $this->assertSame(0, DB::table('comment_recipients')->where('user_id', $client->id)->whereNull('read_at')->count());
        $this->assertSame(1, DB::table('comment_recipients')->where('user_id', $admin->id)->whereNull('read_at')->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(Project $project, string $title, array $attributes = []): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create(['title' => $title, ...$attributes]);
    }

    /**
     * A comment on the task (client side unless overridden) with the user among its recipients.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function notifiedComment(User $recipient, Task $task, array $attributes = []): Comment
    {
        $comment = Comment::factory()->for($task)->clientSide()->create($attributes);
        $comment->recipients()->attach($recipient);

        return $comment;
    }

    private function notificationId(Comment $comment, ?User $recipient = null): int
    {
        return (int) DB::table('comment_recipients')
            ->where('comment_id', $comment->id)
            ->when($recipient, fn ($query) => $query->where('user_id', $recipient?->id))
            ->value('id');
    }
}
