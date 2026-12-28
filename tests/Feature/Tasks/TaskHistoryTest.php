<?php

namespace Tests\Feature\Tasks;

use App\Actions\Activity\RecordActivity;
use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskHistoryTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_the_history_is_collapsed_until_opened(): void
    {
        [$task, $client] = $this->taskWithHistory();

        Livewire::actingAs($client)->test('tasks.history', ['task' => $task])
            ->assertSee('Show history')
            ->assertDontSeeHtml('data-test="activity"')
            ->call('toggle')
            ->assertSee(['changed the priority', 'Hide history'])
            ->assertSeeHtml('data-activity-type="task_priority_changed"');
    }

    public function test_the_history_lists_only_this_tasks_changes_that_the_viewer_may_see(): void
    {
        [$task, $client, $sub] = $this->taskWithHistory();
        $otherTask = Task::factory()->for($task->taskList)->create();
        $otherActivity = app(RecordActivity::class)->taskCreated(User::factory()->admin()->create(), $otherTask);

        Livewire::actingAs($client)->test('tasks.history', ['task' => $task])
            ->call('toggle')
            ->assertSeeHtml('data-activity-type="task_created"')
            ->assertSeeHtml('data-activity-type="task_assigned"')
            ->assertDontSee('SUB-HISTORY-PERSON')
            ->assertDontSeeHtml('data-activity-type="comment_posted"')
            ->assertDontSeeHtml('data-activity="'.$otherActivity->id.'"')
            ->assertDontSeeHtml('data-task-link=');

        $this->assertSame(1, substr_count(
            Livewire::actingAs($sub)->test('tasks.history', ['task' => $task])->call('toggle')->html(),
            'data-activity-type="task_assigned"',
        ));
    }

    public function test_the_history_shows_a_change_made_in_the_flyout(): void
    {
        [$task, $client, $sub] = $this->taskWithHistory();

        $history = Livewire::actingAs($sub)->test('tasks.history', ['task' => $task])->call('toggle')
            ->assertDontSeeHtml('data-activity-type="task_status_changed"');

        app(UpdateTask::class)->handle($sub, $task, ['status' => TaskStatus::QualityAssurance->value]);

        $history->dispatch('task-updated', taskId: $task->id)
            ->assertSeeHtml('data-activity-type="task_status_changed"');
    }

    public function test_the_history_is_empty_once_the_task_is_hidden_from_the_viewer(): void
    {
        [$task, $client] = $this->taskWithHistory();

        $history = Livewire::actingAs($client)->test('tasks.history', ['task' => $task])->call('toggle');

        $task->forceFill(['hidden_from_clients' => true])->save();

        $history->call('loadMore')
            ->assertSee('No history yet.')
            ->assertDontSeeHtml('data-test="activity"');
    }

    /**
     * A task created by an admin, assigned to a client and a subcontractor, with a priority change by the client and
     * a comment on the client side.
     *
     * @return array{Task, User, User}
     */
    private function taskWithHistory(): array
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $sub = User::factory()->subcontractor()->create(['name' => 'SUB-HISTORY-PERSON']);
        $project->members()->attach($sub);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $record = app(RecordActivity::class);

        $record->taskCreated($admin, $task);
        $record->taskAssigned($admin, $task, $client);
        $record->taskAssigned($admin, $task, $sub);
        app(UpdateTask::class)->handle($client, $task, ['priority' => 3]);
        $comment = Comment::factory()->for($task)->clientSide()->create();
        $record->commentPosted($comment, $task);

        return [$task, $client, $sub];
    }
}
