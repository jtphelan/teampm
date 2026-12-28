<?php

namespace Tests\Feature\Actions\Activity;

use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecordActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_task_diff_records_one_activity_per_change_with_its_audience_and_values_only(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        $toList = TaskList::factory()->for($task->project)->create();

        app(RecordActivity::class)->taskChanged($admin, $task, [
            'title' => ['from' => 'OLD-TITLE', 'to' => 'NEW-TITLE'],
            'client_description' => ['from' => null, 'to' => '<p>CLIENT-BRIEF</p>'],
            'subcontractor_description' => ['from' => null, 'to' => '<p>SUB-BRIEF</p>'],
            'status' => ['from' => TaskStatus::NotStarted, 'to' => TaskStatus::InProgress],
            'priority' => ['from' => TaskPriority::Low, 'to' => TaskPriority::High],
            'due_on' => ['from' => null, 'to' => CarbonImmutable::parse('2026-12-24')],
            'estimated_minutes' => ['from' => 30, 'to' => null],
            'task_list_id' => ['from' => $task->task_list_id, 'to' => $toList->id],
            'hidden_from_clients' => ['from' => false, 'to' => true],
            'hidden_from_subcontractors' => ['from' => true, 'to' => false],
            'position' => ['from' => 1, 'to' => 4],
        ]);

        $recorded = Activity::query()->orderBy('id')->get()
            ->map(fn (Activity $activity): array => [
                $activity->type,
                $activity->audience,
                $activity->properties,
                $activity->task_list_id,
            ])
            ->all();

        $this->assertSame([
            [ActivityType::TaskRenamed, AttachmentAudience::Both, null, null],
            [ActivityType::TaskDescriptionUpdated, AttachmentAudience::Client, null, null],
            [ActivityType::TaskDescriptionUpdated, AttachmentAudience::Subcontractor, null, null],
            [ActivityType::TaskStatusChanged, AttachmentAudience::Both, ['from' => 'not_started', 'to' => 'in_progress'], null],
            [ActivityType::TaskPriorityChanged, AttachmentAudience::Both, ['from' => 1, 'to' => 3], null],
            [ActivityType::TaskDueDateChanged, AttachmentAudience::Both, ['from' => null, 'to' => '2026-12-24'], null],
            [ActivityType::TaskEstimateChanged, AttachmentAudience::Both, ['from' => 30, 'to' => null], null],
            [ActivityType::TaskMoved, AttachmentAudience::Both, null, $toList->id],
            [ActivityType::TaskVisibilityChanged, AttachmentAudience::AdminsOnly, ['hidden_from_clients' => true, 'hidden_from_subcontractors' => false], null],
        ], $recorded);

        $this->assertSame(9, Activity::query()->where('task_id', $task->id)->where('actor_id', $admin->id)->where('project_id', $task->project_id)->count());

        $stored = (string) json_encode(Activity::query()->get()->toArray());

        foreach (['OLD-TITLE', 'NEW-TITLE', 'CLIENT-BRIEF', 'SUB-BRIEF'] as $text) {
            $this->assertStringNotContainsString($text, $stored);
        }
    }

    /**
     * @return array<string, array{TaskStatus, TaskStatus, ActivityType, array<string, string>|null}>
     */
    public static function statusChanges(): array
    {
        return [
            'completed' => [TaskStatus::QualityAssurance, TaskStatus::Completed, ActivityType::TaskCompleted, null],
            'reopened' => [TaskStatus::Completed, TaskStatus::InProgress, ActivityType::TaskReopened, ['to' => 'in_progress']],
            'other change' => [TaskStatus::InProgress, TaskStatus::QualityAssurance, ActivityType::TaskStatusChanged, ['from' => 'in_progress', 'to' => 'qa']],
        ];
    }

    /**
     * @param  array<string, string>|null  $properties
     */
    #[DataProvider('statusChanges')]
    public function test_completing_and_reopening_are_their_own_activities(TaskStatus $from, TaskStatus $to, ActivityType $type, ?array $properties): void
    {
        app(RecordActivity::class)->taskChanged(User::factory()->admin()->create(), Task::factory()->create(), [
            'status' => ['from' => $from, 'to' => $to],
        ]);

        $activity = Activity::query()->sole();
        $this->assertSame($type, $activity->type);
        $this->assertSame($properties, $activity->properties);
    }

    /**
     * @return array<string, array{UserType, AttachmentAudience}>
     */
    public static function assigneeAudiences(): array
    {
        return [
            'admin' => [UserType::Admin, AttachmentAudience::Both],
            'client' => [UserType::Client, AttachmentAudience::Client],
            'subcontractor' => [UserType::Subcontractor, AttachmentAudience::Subcontractor],
        ];
    }

    #[DataProvider('assigneeAudiences')]
    public function test_an_assignment_is_seen_by_the_people_who_may_see_the_assignee(UserType $type, AttachmentAudience $audience): void
    {
        $assignee = User::factory()->create(['type' => $type]);
        $task = Task::factory()->create();
        $record = app(RecordActivity::class);

        $assigned = $record->taskAssigned(User::factory()->admin()->create(), $task, $assignee);
        $unassigned = $record->taskUnassigned(User::factory()->admin()->create(), $task, $assignee);

        $this->assertSame([ActivityType::TaskAssigned, $audience, $assignee->id], [$assigned->type, $assigned->audience, $assigned->assignee_id]);
        $this->assertSame([ActivityType::TaskUnassigned, $audience, $assignee->id], [$unassigned->type, $unassigned->audience, $unassigned->assignee_id]);
    }

    public function test_a_tag_change_stores_the_tag_ids_and_an_empty_one_records_nothing(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        $record = app(RecordActivity::class);

        $this->assertNull($record->taskTagsChanged($admin, $task, [], []));

        $activity = $record->taskTagsChanged($admin, $task, [3, 5], [7]);

        $this->assertSame(ActivityType::TaskTagsChanged, $activity?->type);
        $this->assertSame(['added' => [3, 5], 'removed' => [7]], $activity->properties);
        $this->assertSame(1, Activity::query()->count());
    }

    public function test_deleting_and_restoring_a_task_are_for_admins_only(): void
    {
        $task = Task::factory()->create();
        $admin = User::factory()->admin()->create();
        $record = app(RecordActivity::class);

        $this->assertSame(AttachmentAudience::AdminsOnly, $record->taskDeleted($admin, $task)->audience);
        $this->assertSame(AttachmentAudience::AdminsOnly, $record->taskRestored($admin, $task)->audience);
    }

    public function test_a_comment_is_recorded_for_its_side_by_its_author(): void
    {
        $comment = Comment::factory()->subcontractorSide()->for(User::factory()->subcontractor(), 'author')->create();

        $activity = app(RecordActivity::class)->commentPosted($comment, $comment->task);

        $this->assertSame(ActivityType::CommentPosted, $activity->type);
        $this->assertSame(AttachmentAudience::Subcontractor, $activity->audience);
        $this->assertSame([$comment->author_id, $comment->task_id, $comment->id, $comment->task->project_id], [
            $activity->actor_id, $activity->task_id, $activity->comment_id, $activity->project_id,
        ]);
    }

    public function test_a_file_is_recorded_for_its_audience_unless_it_belongs_to_a_comment(): void
    {
        $record = app(RecordActivity::class);
        $taskFile = Attachment::factory()->forAudience(AttachmentAudience::Subcontractor)->create();
        $projectFile = Attachment::factory()->projectFile($taskFile->project)->forAudience(AttachmentAudience::AdminsOnly)->create();
        $commentFile = Attachment::factory()->forComment(Comment::factory()->create())->create();

        $forTask = $record->fileUploaded($taskFile);
        $forProject = $record->fileUploaded($projectFile);

        $this->assertNull($record->fileUploaded($commentFile));
        $this->assertSame([AttachmentAudience::Subcontractor, $taskFile->task_id, $taskFile->uploader_id], [$forTask?->audience, $forTask?->task_id, $forTask?->actor_id]);
        $this->assertSame([AttachmentAudience::AdminsOnly, null, $projectFile->project_id], [$forProject?->audience, $forProject?->task_id, $forProject?->project_id]);
    }

    public function test_time_is_shown_to_subcontractors_only_when_they_logged_it(): void
    {
        $record = app(RecordActivity::class);
        $sub = User::factory()->subcontractor()->create();
        $admin = User::factory()->admin()->create();

        $subTime = $record->timeLogged(TimeEntry::factory()->for($sub)->create(), $sub);
        $adminTime = $record->timeLogged(TimeEntry::factory()->for($admin)->create(), $admin);

        $this->assertSame([AttachmentAudience::Subcontractor, $sub->id], [$subTime->audience, $subTime->actor_id]);
        $this->assertSame([AttachmentAudience::AdminsOnly, $admin->id], [$adminTime->audience, $adminTime->actor_id]);
    }

    public function test_notebooks_take_their_audience_and_lists_record_renames_and_visibility_changes(): void
    {
        $record = app(RecordActivity::class);
        $admin = User::factory()->admin()->create();
        $notebook = Notebook::factory()->forAudience(AttachmentAudience::Client)->create();
        $list = TaskList::factory()->create();

        $this->assertSame(AttachmentAudience::Client, $record->notebookUpdated($admin, $notebook)->audience);

        $record->taskListChanged($admin, $list, [
            'name' => ['from' => 'Old', 'to' => 'New'],
            'description' => ['from' => null, 'to' => 'Notes'],
            'hidden_from_subcontractors' => ['from' => false, 'to' => true],
        ]);

        $this->assertSame(
            [[ActivityType::TaskListRenamed, AttachmentAudience::Both], [ActivityType::TaskListVisibilityChanged, AttachmentAudience::AdminsOnly]],
            Activity::query()->where('task_list_id', $list->id)->orderBy('id')->get()->map(fn (Activity $a): array => [$a->type, $a->audience])->all(),
        );
    }
}
