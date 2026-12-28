<?php

namespace Tests\Feature\Visibility;

use App\Actions\Activity\RecordActivity;
use App\Enums\AttachmentAudience;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every visibleTo() scope must return exactly the records the matching policy lets the user view.
 */
class ScopeMatchesPolicyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, class-string<Model>, bool}>
     */
    public static function viewersAndModels(): array
    {
        $viewers = [
            'admin' => true,
            'client member' => true,
            'client of another company' => true,
            'client of the same company, not a member' => false,
            'sub member' => true,
            'sub, not a member' => false,
            'deactivated client member' => false,
            'deactivated admin' => false,
        ];

        $models = [
            Project::class,
            TaskList::class,
            Task::class,
            Comment::class,
            Attachment::class,
            Notebook::class,
            TimeEntry::class,
            Activity::class,
        ];

        $cases = [];

        foreach ($viewers as $viewer => $seesRecords) {
            foreach ($models as $model) {
                $seesTime = in_array($viewer, ['admin', 'sub member', 'sub, not a member'], true);

                $cases[$viewer.': '.class_basename($model)] = [
                    $viewer,
                    $model,
                    $model === TimeEntry::class ? $seesTime : $seesRecords,
                ];
            }
        }

        return $cases;
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('viewersAndModels')]
    public function test_scope_returns_exactly_the_records_the_policy_allows(string $viewer, string $model, bool $seesRecords): void
    {
        $user = $this->buildDataset()[$viewer];

        $scoped = $model::query()->visibleTo($user)->pluck('id')->sort()->values()->all();

        $allowed = $this->candidates($model)
            ->filter(fn (Model $record): bool => $user->can('view', $record))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame($allowed, $scoped);
        $this->assertSame($seesRecords, $allowed !== []);
    }

    /**
     * Every record of the model, including trashed ones, so the scope is checked against them too.
     *
     * @param  class-string<Model>  $model
     * @return Collection<int, Model>
     */
    private function candidates(string $model): Collection
    {
        /** @var Builder<Model> $query */
        $query = in_array($model, [Task::class, Comment::class, Notebook::class], true)
            ? $model::query()->withTrashed()
            : $model::query();

        return $query->get();
    }

    /**
     * Two companies; projects with and without the viewer as a member; lists and tasks hidden from each side;
     * a trashed task and trashed comment; comments on both sides and files for every audience on every task; project
     * files and notebooks for every audience, and a trashed notebook; and the activity recorded for all of it, including
     * moves into hidden lists, assignees of every type and time logged by each kind of user.
     *
     * @return array<string, User>
     */
    private function buildDataset(): array
    {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();

        $admin = User::factory()->admin()->create();

        $users = [
            'admin' => $admin,
            'client member' => User::factory()->client($companyA)->create(),
            'client of another company' => User::factory()->client($companyB)->create(),
            'client of the same company, not a member' => User::factory()->client($companyA)->create(),
            'sub member' => User::factory()->subcontractor()->create(),
            'sub, not a member' => User::factory()->subcontractor()->create(),
            'deactivated client member' => User::factory()->client($companyA)->deactivated()->create(),
            'deactivated admin' => User::factory()->admin()->deactivated()->create(),
        ];

        $sharedProject = Project::factory()->for($companyA)->create();
        $sharedProject->members()->attach([
            $users['client member']->id,
            $users['sub member']->id,
            $users['deactivated client member']->id,
        ]);

        $clientOnlyProject = Project::factory()->for($companyA)->create();
        $clientOnlyProject->members()->attach($users['client member']);

        $otherCompanyProject = Project::factory()->for($companyB)->create();
        $otherCompanyProject->members()->attach([$users['client of another company']->id, $users['sub member']->id]);

        $unstaffedProject = Project::factory()->for($companyA)->create();

        foreach ([$sharedProject, $clientOnlyProject, $otherCompanyProject, $unstaffedProject] as $project) {
            $this->populate($project, $admin);
        }

        $record = app(RecordActivity::class);

        foreach ($sharedProject->tasks()->withTrashed()->get() as $task) {
            foreach ([$users['sub member'], $users['sub, not a member'], $admin] as $timeKeeper) {
                $record->timeLogged(TimeEntry::factory()->for($timeKeeper)->for($task)->create(), $timeKeeper);
            }
        }

        return $users;
    }

    private function populate(Project $project, User $admin): void
    {
        $record = app(RecordActivity::class);
        $assignees = [$admin, User::factory()->client($project->company)->create(), User::factory()->subcontractor()->create()];

        foreach (AttachmentAudience::cases() as $audience) {
            $record->fileUploaded(Attachment::factory()->projectFile($project)->recycle($admin)->forAudience($audience)->create());
            $record->notebookCreated($admin, Notebook::factory()->for($project)->recycle($admin)->forAudience($audience)->create());
        }

        $trashedNotebook = Notebook::factory()->for($project)->recycle($admin)->create();
        $record->notebookUpdated($admin, $trashedNotebook);
        $trashedNotebook->delete();

        $lists = [
            TaskList::factory()->for($project)->create(),
            TaskList::factory()->for($project)->hiddenFromClients()->create(),
            TaskList::factory()->for($project)->hiddenFromSubcontractors()->create(),
        ];

        foreach ($lists as $list) {
            $record->taskListCreated($admin, $list);
            $record->taskListChanged($admin, $list, [
                'name' => ['from' => 'Old name', 'to' => $list->name],
                'hidden_from_clients' => ['from' => false, 'to' => $list->hidden_from_clients],
            ]);

            $tasks = [
                $this->task($list, $admin)->create(),
                $this->task($list, $admin)->hiddenFromClients()->create(),
                $this->task($list, $admin)->hiddenFromSubcontractors()->create(),
            ];

            $trashedTask = $this->task($list, $admin)->create();
            $tasks[] = $trashedTask;

            foreach ($tasks as $task) {
                $record->taskCreated($admin, $task);
                $record->taskChanged($admin, $task, [
                    'status' => ['from' => TaskStatus::NotStarted, 'to' => TaskStatus::InProgress],
                    'priority' => ['from' => TaskPriority::Low, 'to' => TaskPriority::High],
                    'client_description' => ['from' => null, 'to' => '<p>Client</p>'],
                    'subcontractor_description' => ['from' => null, 'to' => '<p>Sub</p>'],
                    'hidden_from_subcontractors' => ['from' => true, 'to' => false],
                ]);
                $record->taskTagsChanged($admin, $task, [1], []);

                foreach ($lists as $toList) {
                    $record->taskChanged($admin, $task, ['task_list_id' => ['from' => $list->id, 'to' => $toList->id]]);
                }

                foreach ($assignees as $assignee) {
                    $record->taskAssigned($admin, $task, $assignee);
                    $record->taskUnassigned($admin, $task, $assignee);
                }

                $record->commentPosted(Comment::factory()->for($task)->recycle($admin)->clientSide()->create(), $task);
                $record->commentPosted(Comment::factory()->for($task)->recycle($admin)->subcontractorSide()->create(), $task);

                $trashedComment = Comment::factory()->for($task)->recycle($admin)->clientSide()->create();
                $record->commentPosted($trashedComment, $task);
                $trashedComment->delete();

                foreach (AttachmentAudience::cases() as $audience) {
                    $record->fileUploaded(Attachment::factory()->for($task)->recycle($admin)->forAudience($audience)->create());
                }
            }

            $trashedTask->delete();
            $record->taskDeleted($admin, $trashedTask);
        }
    }

    /**
     * @return Factory<Task>
     */
    private function task(TaskList $list, User $admin): Factory
    {
        return Task::factory()->for($list)->recycle($admin);
    }
}
