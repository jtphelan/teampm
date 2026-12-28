<?php

namespace Tests\Feature\Actions\Activity;

use App\Actions\Attachments\DeleteAttachment;
use App\Actions\Attachments\StoreAttachment;
use App\Actions\Attachments\StoreProjectFile;
use App\Actions\Comments\PostComment;
use App\Actions\Notebooks\CreateNotebook;
use App\Actions\Notebooks\UpdateNotebook;
use App\Actions\TaskLists\CreateTaskList;
use App\Actions\TaskLists\DeleteTaskList;
use App\Actions\TaskLists\UpdateTaskList;
use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\DeleteTask;
use App\Actions\Tasks\MoveTask;
use App\Actions\Tasks\RestoreTask;
use App\Actions\Tasks\SyncTaskAssignees;
use App\Actions\Tasks\SyncTaskTags;
use App\Actions\Tasks\UpdateTask;
use App\Actions\Time\DeleteTimeEntry;
use App\Actions\Time\LogTime;
use App\Actions\Time\UserTime;
use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

/**
 * Every action that changes a project records its activity, in the same transaction, by the acting user.
 */
class ActionsRecordActivityTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_creating_a_task_records_it_and_its_assignees(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $list = TaskList::factory()->for($project)->create();

        $task = app(CreateTask::class)->handle($client, $list, ['title' => 'Logo files', 'assignees' => [$client->id]]);

        $this->assertSame([
            [ActivityType::TaskCreated, AttachmentAudience::Both, null],
            [ActivityType::TaskAssigned, AttachmentAudience::Client, $client->id],
        ], $this->recorded($task));
        $this->assertSame(2, Activity::query()->where('actor_id', $client->id)->where('project_id', $project->id)->count());
    }

    public function test_updating_a_task_records_only_what_changed(): void
    {
        $task = Task::factory()->create(['title' => 'Same']);
        $admin = User::factory()->admin()->create();

        app(UpdateTask::class)->handle($admin, $task, ['title' => 'Same', 'priority' => 3]);

        $this->assertSame([[ActivityType::TaskPriorityChanged, AttachmentAudience::Both, null]], $this->recorded($task));

        app(UpdateTask::class)->handle($admin, $task, ['title' => 'Same']);

        $this->assertSame(1, Activity::query()->count());
    }

    public function test_a_refused_or_invalid_change_records_nothing(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $this->assertDeniedAsForbidden(fn () => app(UpdateTask::class)->handle($client, $task, ['status' => 'completed']));
        $this->assertDeniedAsNotFound(fn () => app(UpdateTask::class)->handle(User::factory()->subcontractor()->create(), $task, ['status' => 'qa']));

        try {
            app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, ['priority' => 99]);
            $this->fail('An invalid priority was accepted.');
        } catch (ValidationException) {
            // Expected.
        }

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_moving_a_task_to_another_list_records_the_destination_but_reordering_records_nothing(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        $toList = TaskList::factory()->for($task->project)->create();

        app(MoveTask::class)->handle($admin, $task, $task->taskList, 3);
        $this->assertSame(0, Activity::query()->count());

        app(MoveTask::class)->handle($admin, $task, $toList, 0);

        $activity = Activity::query()->sole();
        $this->assertSame([ActivityType::TaskMoved, $toList->id], [$activity->type, $activity->task_list_id]);
    }

    public function test_assignee_changes_record_who_was_added_and_removed_but_not_people_the_actor_cannot_see(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $otherClient = $this->userOfType(UserType::Client, $project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach([$otherClient->id, $sub->id]);

        app(SyncTaskAssignees::class)->handle($client, $task, [$client->id]);

        $this->assertSame([
            [ActivityType::TaskAssigned, AttachmentAudience::Client, $client->id],
            [ActivityType::TaskUnassigned, AttachmentAudience::Client, $otherClient->id],
        ], $this->recorded($task));
    }

    public function test_tag_changes_are_recorded_once_per_sync(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        $tags = Tag::factory()->count(2)->create();

        app(SyncTaskTags::class)->handle($admin, $task, $tags->modelKeys());
        app(SyncTaskTags::class)->handle($admin, $task, $tags->modelKeys());

        $activity = Activity::query()->sole();
        $this->assertSame(['added' => $tags->modelKeys(), 'removed' => []], $activity->properties);
    }

    public function test_deleting_and_restoring_a_task_are_recorded(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();

        app(DeleteTask::class)->handle($admin, $task);
        app(RestoreTask::class)->handle($admin, $task);

        $this->assertSame([
            [ActivityType::TaskDeleted, AttachmentAudience::AdminsOnly, null],
            [ActivityType::TaskRestored, AttachmentAudience::AdminsOnly, null],
        ], $this->recorded($task));
    }

    public function test_a_comment_with_files_is_one_activity_and_a_standalone_file_is_its_own(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        $comment = app(PostComment::class)->handle($sub, $task, Side::Subcontractor, '<p>Done</p>', files: [['name' => 'shot.png', 'contents' => 'png']]);
        $file = app(StoreAttachment::class)->handle($sub, $task, AttachmentAudience::Subcontractor, ['name' => 'notes.txt', 'contents' => 'notes']);

        $this->assertSame([
            [ActivityType::CommentPosted, AttachmentAudience::Subcontractor, null],
            [ActivityType::FileUploaded, AttachmentAudience::Subcontractor, null],
        ], $this->recorded($task));
        $this->assertSame([$comment->id, $file->id], [
            Activity::query()->where('type', ActivityType::CommentPosted)->value('comment_id'),
            Activity::query()->where('type', ActivityType::FileUploaded)->value('attachment_id'),
        ]);
    }

    public function test_a_project_file_is_recorded_without_a_task_and_deleting_it_removes_its_activity(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        $file = app(StoreProjectFile::class)->handle($admin, $project, AttachmentAudience::AdminsOnly, ['name' => 'logins.txt', 'contents' => 'secret']);

        $activity = Activity::query()->sole();
        $this->assertSame([ActivityType::FileUploaded, AttachmentAudience::AdminsOnly, null, $file->id], [$activity->type, $activity->audience, $activity->task_id, $activity->attachment_id]);

        app(DeleteAttachment::class)->handle($admin, $file);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_logged_and_timed_work_is_recorded_by_its_owner_and_deleting_the_entry_removes_it(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        $entry = app(LogTime::class)->handle($sub, $task, UserTime::today($sub), 30, null, true);

        Timer::factory()->for($sub)->for($task)->create(['started_at' => now()->subDay()]);
        $this->artisan('time:stop-stale-timers')->assertSuccessful();

        $this->assertSame(2, Activity::query()->where('type', ActivityType::TimeLogged)->where('actor_id', $sub->id)->where('audience', AttachmentAudience::Subcontractor)->count());

        app(DeleteTimeEntry::class)->handle($sub, $entry);

        $this->assertSame(1, Activity::query()->count());
    }

    public function test_notebook_saves_are_recorded_only_when_their_content_changes(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $data = ['title' => 'Access', 'body' => '<p>Logins</p>', 'audience' => AttachmentAudience::AdminsOnly->value];

        $notebook = app(CreateNotebook::class)->handle($admin, $project, $data);
        app(UpdateNotebook::class)->handle($admin, $notebook, $data);
        app(UpdateNotebook::class)->handle($admin, $notebook, [...$data, 'title' => 'Access details']);

        $this->assertSame(
            [ActivityType::NotebookCreated, ActivityType::NotebookUpdated],
            Activity::query()->where('notebook_id', $notebook->id)->orderBy('id')->pluck('type')->all(),
        );
    }

    public function test_list_changes_are_recorded_and_deleting_the_list_removes_them(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        $list = app(CreateTaskList::class)->handle($admin, $project, ['name' => 'Design']);
        app(UpdateTaskList::class)->handle($admin, $list, ['name' => 'Design phase', 'hidden_from_clients' => true]);

        $this->assertSame(
            [ActivityType::TaskListCreated, ActivityType::TaskListRenamed, ActivityType::TaskListVisibilityChanged],
            Activity::query()->where('task_list_id', $list->id)->orderBy('id')->pluck('type')->all(),
        );

        app(DeleteTaskList::class)->handle($admin, $list);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_an_action_that_fails_after_its_change_leaves_no_activity(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        Activity::creating(fn () => throw new AuthorizationException('Simulated failure.'));

        try {
            app(UpdateTask::class)->handle($admin, $task, ['priority' => 3]);
            $this->fail('The simulated failure was not raised.');
        } catch (AuthorizationException) {
            // Expected.
        }

        $this->assertSame(2, $task->refresh()->priority->value);
    }

    /**
     * The task's activities in order, as [type, audience, assignee id].
     *
     * @return list<array{ActivityType, AttachmentAudience, int|null}>
     */
    private function recorded(Task $task): array
    {
        return Activity::query()->where('task_id', $task->id)->orderBy('id')->get()
            ->map(fn (Activity $activity): array => [$activity->type, $activity->audience, $activity->assignee_id])
            ->values()
            ->all();
    }
}
