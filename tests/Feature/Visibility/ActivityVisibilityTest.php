<?php

namespace Tests\Feature\Visibility;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

/**
 * Activity::visibleTo() follows the records an activity points at as they are now (ScopeMatchesPolicyTest checks it
 * against ActivityPolicy for every kind of record).
 */
class ActivityVisibilityTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private Project $project;

    private User $admin;

    private User $client;

    private User $subcontractor;

    private RecordActivity $record;

    protected function setUp(): void
    {
        parent::setUp();

        $this->record = app(RecordActivity::class);
    }

    public function test_a_move_into_a_list_hidden_from_a_side_is_hidden_from_that_side(): void
    {
        $this->members();
        $task = $this->task();
        $hiddenList = TaskList::factory()->for($this->project)->hiddenFromClients()->create();

        $this->record->taskChanged($this->admin, $task, ['task_list_id' => ['from' => $task->task_list_id, 'to' => $hiddenList->id]]);

        $this->assertSame([], $this->visibleTypes($this->client));
        $this->assertSame([ActivityType::TaskMoved], $this->visibleTypes($this->subcontractor));
    }

    public function test_only_admins_keep_seeing_the_history_of_a_deleted_task(): void
    {
        $this->members();
        $task = $this->task();
        $this->record->taskCreated($this->admin, $task);
        $task->delete();
        $this->record->taskDeleted($this->admin, $task);

        $this->assertSame([ActivityType::TaskCreated, ActivityType::TaskDeleted], $this->visibleTypes($this->admin));
        $this->assertSame([], $this->visibleTypes($this->client));
        $this->assertSame([], $this->visibleTypes($this->subcontractor));
    }

    public function test_a_deleted_comment_takes_its_activity_with_it(): void
    {
        $this->members();
        $comment = Comment::factory()->for($this->task())->clientSide()->create();
        $this->record->commentPosted($comment, $comment->task);

        $this->assertSame([ActivityType::CommentPosted], $this->visibleTypes($this->client));
        $this->assertSame([], $this->visibleTypes($this->subcontractor));

        $comment->delete();

        $this->assertSame([], $this->visibleTypes($this->client));
        $this->assertSame([], $this->visibleTypes($this->admin));
    }

    public function test_narrowing_a_notebooks_audience_hides_its_earlier_activity(): void
    {
        $this->members();
        $notebook = Notebook::factory()->for($this->project)->forAudience(AttachmentAudience::Both)->create();
        $this->record->notebookCreated($this->admin, $notebook);

        $this->assertSame([ActivityType::NotebookCreated], $this->visibleTypes($this->client));

        $notebook->forceFill(['audience' => AttachmentAudience::AdminsOnly])->save();

        $this->assertSame([], $this->visibleTypes($this->client));
        $this->assertSame([ActivityType::NotebookCreated], $this->visibleTypes($this->admin));
    }

    public function test_subcontractors_see_only_their_own_time_on_tasks_they_can_still_see(): void
    {
        $this->members();
        $otherSub = $this->userOfType(UserType::Subcontractor, $this->project);
        $task = $this->task();
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($this->project))->hiddenFromSubcontractors()->create();

        foreach ([[$this->subcontractor, $task], [$otherSub, $task], [$this->subcontractor, $hiddenTask]] as [$user, $on]) {
            $this->record->timeLogged(TimeEntry::factory()->for($user)->for($on)->create(), $user);
        }

        $this->assertSame([$this->subcontractor->id], Activity::query()->visibleTo($this->subcontractor)->pluck('actor_id')->all());
        $this->assertSame([], $this->visibleTypes($this->client));
        $this->assertCount(3, $this->visibleTypes($this->admin));
    }

    public function test_assignments_follow_who_may_see_the_assignee(): void
    {
        $this->members();
        $task = $this->task();
        $this->record->taskAssigned($this->admin, $task, $this->subcontractor);
        $this->record->taskAssigned($this->admin, $task, $this->client);
        $this->record->taskAssigned($this->admin, $task, $this->admin);

        $assigneesSeenBy = fn (User $viewer): array => Activity::query()->visibleTo($viewer)->orderBy('id')->pluck('assignee_id')->all();

        $this->assertSame([$this->client->id, $this->admin->id], $assigneesSeenBy($this->client));
        $this->assertSame([$this->subcontractor->id, $this->admin->id], $assigneesSeenBy($this->subcontractor));
    }

    public function test_deactivated_people_and_non_members_see_nothing(): void
    {
        $this->members();
        $this->record->taskCreated($this->admin, $this->task());

        $this->assertSame([ActivityType::TaskCreated], $this->visibleTypes($this->client));
        $this->assertSame([], $this->visibleTypes(User::factory()->client($this->project->company)->create()));

        $this->client->forceFill(['deactivated_at' => now()])->save();

        $this->assertSame([], $this->visibleTypes($this->client));
    }

    private function members(): void
    {
        $this->project = Project::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->client = $this->userOfType(UserType::Client, $this->project);
        $this->subcontractor = $this->userOfType(UserType::Subcontractor, $this->project);
    }

    private function task(): Task
    {
        return Task::factory()->for(TaskList::factory()->for($this->project))->create();
    }

    /**
     * @return list<ActivityType>
     */
    private function visibleTypes(User $viewer): array
    {
        return Activity::query()->visibleTo($viewer)->orderBy('id')->pluck('type')->all();
    }
}
