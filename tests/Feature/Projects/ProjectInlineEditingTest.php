<?php

namespace Tests\Feature\Projects;

use App\Enums\AttachmentAudience;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

/**
 * Inline editing in the project's task list: the row cells, the tag ×, the quick-actions toolbar and the shared
 * projects.inline-editor component, which changes one field of one task through the foundation actions.
 */
class ProjectInlineEditingTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private function editor(User $viewer, Project $project): Testable
    {
        return Livewire::actingAs($viewer)->test('projects.inline-editor', ['project' => $project]);
    }

    private function listPage(User $viewer, Project $project): Testable
    {
        return Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $project]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function taskIn(Project $project, array $attributes = []): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create($attributes);
    }

    public function test_admin_sets_and_clears_the_due_date(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $editor = $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'due_on')
            ->set('dueOn', '2026-12-24')
            ->assertDispatched('task-updated', taskId: $task->id)
            ->assertNotDispatched('toast-show');

        $this->assertSame('2026-12-24', $task->refresh()->due_on?->toDateString());

        $editor->call('clearDueOn')->assertSet('dueOn', null);

        $this->assertNull($task->refresh()->due_on);
    }

    public function test_admin_saves_and_clears_the_estimate_and_invalid_minutes_are_rejected(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['estimated_minutes' => 60]);

        $editor = $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'estimated_minutes')
            ->assertSet('estimateHours', '1')
            ->assertSet('estimateMinutes', '0')
            ->set('estimateHours', '4')
            ->set('estimateMinutes', '75')
            ->call('saveEstimate')
            ->assertHasErrors(['estimateMinutes' => 'max']);

        $this->assertSame(60, $task->refresh()->estimated_minutes);

        $editor->set('estimateMinutes', '30')
            ->call('saveEstimate')
            ->assertHasNoErrors()
            ->assertReturned(true)
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertSame(270, $task->refresh()->estimated_minutes);

        $editor->call('clearEstimate')->assertReturned(true);

        $this->assertNull($task->refresh()->estimated_minutes);
    }

    public function test_admin_sets_the_priority_and_completes_the_task_from_its_status(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = User::factory()->admin()->create();

        $this->editor($admin, $project)
            ->call('open', $task->id, 'priority')
            ->assertSeeInOrder(['Low', 'Medium', 'High'])
            ->call('setPriority', TaskPriority::High->value)
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertSame(TaskPriority::High, $task->refresh()->priority);

        $this->editor($admin, $project)
            ->call('open', $task->id, 'status')
            ->assertSeeInOrder(['Not started', 'In progress', 'QA', 'Completed'])
            ->call('setStatus', TaskStatus::Completed->value)
            ->assertDispatched('task-updated', taskId: $task->id);

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame(now()->toDateTimeString(), $task->completed_at?->toDateTimeString());
    }

    public function test_admin_toggles_and_clears_tags_and_removes_one_from_a_row(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        [$brand, $copy, $urgent] = Tag::factory()->count(3)->sequence(['name' => 'Brand'], ['name' => 'Copy'], ['name' => 'Urgent'])->create();
        $task->tags()->attach($brand);

        $editor = $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'tags')
            ->assertSee('1 selected tag')
            ->call('toggleTag', $copy->id)
            ->assertSee('2 selected tags')
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertEqualsCanonicalizing([$brand->id, $copy->id], $task->tags()->pluck('tags.id')->all());

        $editor->call('toggleTag', $brand->id)->call('toggleTag', $urgent->id);

        $this->assertEqualsCanonicalizing([$copy->id, $urgent->id], $task->tags()->pluck('tags.id')->all());

        $editor->call('removeTag', $task->id, $copy->id)->assertDispatched('task-updated', taskId: $task->id);

        $this->assertSame([$urgent->id], $task->tags()->pluck('tags.id')->all());

        $editor->call('clearTags');

        $this->assertSame(0, $task->tags()->count());
    }

    public function test_admin_toggles_and_clears_assignees(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $client = $this->userOfType(UserType::Client, $project);
        $task->assignees()->attach($sub);

        $editor = $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'assignees')
            ->call('toggleAssignee', $client->id)
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertEqualsCanonicalizing([$sub->id, $client->id], $task->assignees()->pluck('users.id')->all());

        $editor->call('toggleAssignee', $sub->id);

        $this->assertSame([$client->id], $task->assignees()->pluck('users.id')->all());

        $editor->call('clearAssignees');

        $this->assertSame(0, $task->assignees()->count());
    }

    public function test_an_assignee_who_cannot_view_the_task_is_refused_with_a_toast(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['hidden_from_clients' => true]);
        $client = $this->userOfType(UserType::Client, $project);

        $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'assignees')
            ->call('toggleAssignee', $client->id)
            ->assertDispatched('toast-show')
            ->assertNotDispatched('task-updated');

        $this->assertSame(0, $task->assignees()->count());
    }

    public function test_subcontractor_moves_the_status_only_between_the_unfinished_statuses(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $editor = $this->editor($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('open', $task->id, 'status')
            ->assertSeeInOrder(['Not started', 'In progress', 'QA'])
            ->assertDontSee('Completed')
            ->call('setStatus', TaskStatus::InProgress->value)
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);

        $editor->call('setStatus', TaskStatus::Completed->value)->assertDispatched('toast-show');

        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);
    }

    public function test_subcontractor_cannot_open_the_status_of_a_completed_task(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['status' => TaskStatus::Completed]);

        $this->editor($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('open', $task->id, 'status')
            ->assertForbidden();
    }

    /**
     * @return array<string, array{UserType, string}>
     */
    public static function refusedFields(): array
    {
        $cases = [];

        foreach (['due_on', 'estimated_minutes', 'priority'] as $field) {
            $cases["subcontractor: {$field}"] = [UserType::Subcontractor, $field];
        }

        foreach (['estimated_minutes', 'status'] as $field) {
            $cases["client: {$field}"] = [UserType::Client, $field];
        }

        return $cases;
    }

    #[DataProvider('refusedFields')]
    public function test_members_cannot_open_a_field_they_may_not_change(UserType $type, string $field): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $this->editor($this->userOfType($type, $project), $project)
            ->call('open', $task->id, $field)
            ->assertForbidden()
            ->assertSet('taskId', null);
    }

    public function test_forged_changes_by_a_subcontractor_are_refused_and_change_nothing(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['due_on' => '2026-12-01', 'estimated_minutes' => 30]);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        foreach ([
            'due date' => fn (Testable $editor) => $editor->set('dueOn', '2027-01-01'),
            'cleared due date' => fn (Testable $editor) => $editor->call('clearDueOn'),
            'estimate' => fn (Testable $editor) => $editor->set('estimateHours', '9')->call('saveEstimate'),
            'priority' => fn (Testable $editor) => $editor->call('setPriority', TaskPriority::High->value),
        ] as $change => $forge) {
            $editor = $this->editor($sub, $project)->call('open', $task->id, 'status');

            $forge($editor)->assertDispatched('toast-show')->assertNotDispatched('task-updated');
        }

        $task->refresh();
        $this->assertSame('2026-12-01', $task->due_on?->toDateString());
        $this->assertSame(30, $task->estimated_minutes);
        $this->assertSame(TaskPriority::Medium, $task->priority);
    }

    public function test_client_changes_are_refused(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['estimated_minutes' => 30]);
        $client = $this->userOfType(UserType::Client, $project);

        foreach ([
            'status' => fn (Testable $editor) => $editor->call('setStatus', TaskStatus::InProgress->value),
            'estimate' => fn (Testable $editor) => $editor->set('estimateHours', '9')->call('saveEstimate'),
        ] as $change => $forge) {
            $editor = $this->editor($client, $project)->call('open', $task->id, 'priority');

            $forge($editor)->assertDispatched('toast-show')->assertNotDispatched('task-updated');
        }

        // Nothing was opened, so there is no task to change.
        $this->editor($client, $project)
            ->call('setStatus', TaskStatus::InProgress->value)
            ->assertNotFound();

        $task->refresh();
        $this->assertSame(TaskStatus::NotStarted, $task->status);
        $this->assertSame(30, $task->estimated_minutes);
    }

    public function test_client_sets_the_priority_and_due_date_of_a_task_someone_else_created(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $this->editor($client, $project)
            ->call('open', $task->id, 'priority')
            ->call('setPriority', TaskPriority::High->value)
            ->assertDispatched('task-updated', taskId: $task->id)
            ->assertNotDispatched('toast-show');

        $this->editor($client, $project)
            ->call('open', $task->id, 'due_on')
            ->set('dueOn', '2026-12-24')
            ->assertDispatched('task-updated', taskId: $task->id)
            ->assertNotDispatched('toast-show');

        $task->refresh();
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
    }

    public function test_client_assigns_and_clears_their_side_while_the_subcontractors_stay_assigned_unseen(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $colleague = $this->userOfType(UserType::Client, $project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $sub->update(['name' => 'Zed Subcontractor']);
        $task->assignees()->attach($sub);

        $editor = $this->editor($client, $project)
            ->call('open', $task->id, 'assignees')
            ->assertSee('0 assignees')
            ->assertDontSee('Zed Subcontractor')
            ->call('toggleAssignee', $colleague->id)
            ->assertDispatched('task-updated', taskId: $task->id)
            ->assertSee('1 assignee')
            ->assertDontSee('Zed Subcontractor');

        $this->assertEqualsCanonicalizing([$sub->id, $colleague->id], $task->assignees()->pluck('users.id')->all());

        $editor->call('clearAssignees');

        $this->assertSame([$sub->id], $task->assignees()->pluck('users.id')->all());

        $editor->call('toggleAssignee', $sub->id)->assertDispatched('toast-show');

        $this->assertSame([$sub->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_subcontractor_tags_a_task_with_existing_tags_and_removes_one_from_a_row(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        [$brand, $copy] = Tag::factory()->count(2)->sequence(['name' => 'Brand'], ['name' => 'Copy'])->create();
        $task->tags()->attach($brand);

        $editor = $this->editor($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('open', $task->id, 'tags')
            ->call('toggleTag', $copy->id)
            ->assertDispatched('task-updated', taskId: $task->id);

        $this->assertEqualsCanonicalizing([$brand->id, $copy->id], $task->tags()->pluck('tags.id')->all());

        $editor->call('removeTag', $task->id, $brand->id)->assertDispatched('task-updated', taskId: $task->id);

        $this->assertSame([$copy->id], $task->tags()->pluck('tags.id')->all());
    }

    public function test_tasks_the_viewer_cannot_see_and_unknown_fields_get_404(): void
    {
        $project = Project::factory()->create();
        $hidden = $this->taskIn($project, ['hidden_from_subcontractors' => true]);
        $foreign = $this->taskIn(Project::factory()->create());
        $tag = Tag::factory()->create();
        $hidden->tags()->attach($tag);
        $foreign->tags()->attach($tag);

        $this->editor($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('open', $hidden->id, 'status')
            ->assertNotFound();

        $admin = User::factory()->admin()->create();

        $this->editor($admin, $project)->call('open', $foreign->id, 'status')->assertNotFound();
        $this->editor($admin, $project)->call('removeTag', $foreign->id, $tag->id)->assertNotFound();
        $this->editor($admin, $project)->call('open', $hidden->id, 'title')->assertNotFound();

        $this->assertSame([$tag->id], $foreign->tags()->pluck('tags.id')->all());
    }

    public function test_assignee_options_are_the_active_people_who_can_view_the_task(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project, ['hidden_from_clients' => true]);
        User::factory()->admin()->create(['name' => 'Avery Admin']);
        User::factory()->subcontractor()->create(['name' => 'Sam Member'])->projects()->attach($project);
        User::factory()->subcontractor()->create(['name' => 'Nina Outsider']);
        User::factory()->subcontractor()->deactivated()->create(['name' => 'Dora Deactivated'])->projects()->attach($project);
        User::factory()->client($project->company)->create(['name' => 'Casey Client'])->projects()->attach($project);

        $this->editor(User::factory()->admin()->create(), $project)
            ->call('open', $task->id, 'assignees')
            ->assertSee(['Avery Admin', 'Sam Member'])
            ->assertDontSee(['Nina Outsider', 'Dora Deactivated', 'Casey Client']);
    }

    public function test_options_are_only_rendered_for_the_task_and_field_being_edited(): void
    {
        $project = Project::factory()->create();
        $tasks = Task::factory()->for(TaskList::factory()->for($project))->count(3)->create();
        Tag::factory()->create(['name' => 'Zebra tag']);
        $this->userOfType(UserType::Subcontractor, $project)->update(['name' => 'Quentin Assignable']);
        $admin = User::factory()->admin()->create();

        $this->listPage($admin, $project)->assertDontSee(['Zebra tag', 'Quentin Assignable']);

        $editor = $this->editor($admin, $project)->assertDontSee(['Zebra tag', 'Quentin Assignable']);

        $tagsHtml = $editor->call('open', $tasks[1]->id, 'tags')->html();
        $this->assertSame(1, substr_count($tagsHtml, 'Zebra tag'));
        $this->assertStringNotContainsString('Quentin Assignable', $tagsHtml);

        $assigneesHtml = $editor->call('open', $tasks[1]->id, 'assignees')->html();
        $this->assertSame(1, substr_count($assigneesHtml, 'Quentin Assignable'));
        $this->assertStringNotContainsString('Zebra tag', $assigneesHtml);
    }

    public function test_rows_offer_only_what_each_viewer_may_change(): void
    {
        $project = Project::factory()->create();
        $open = $this->taskIn($project, ['due_on' => '2026-12-01']);
        $this->taskIn($project, ['due_on' => '2026-12-01', 'status' => TaskStatus::Completed]);
        $tag = Tag::factory()->create();
        $open->tags()->attach($tag);
        $open->assignees()->attach(User::factory()->admin()->create());

        $admin = $this->listPage(User::factory()->admin()->create(), $project)->set('incompleteOnly', false);
        $admin->assertSeeHtml('data-row-actions="due_on estimated_minutes assignees priority status tags comment files time"')
            ->assertSeeHtml('data-remove-tag="'.$tag->id.'"');

        foreach (['due_on', 'assignees', 'priority', 'status'] as $field) {
            $admin->assertSeeHtml('data-inline-edit="'.$field.'"');
        }

        $sub = $this->listPage($this->userOfType(UserType::Subcontractor, $project), $project)->set('incompleteOnly', false);
        $subHtml = $sub->html();
        $this->assertSame(2, substr_count($subHtml, 'data-inline-edit='));
        $this->assertSame(1, substr_count($subHtml, 'data-inline-edit="assignees"'));
        $this->assertSame(1, substr_count($subHtml, 'data-inline-edit="status"'));
        $this->assertSame(1, substr_count($subHtml, 'data-row-actions="assignees status tags comment files time"'));
        $this->assertSame(1, substr_count($subHtml, 'data-row-actions="assignees tags comment files time"'));
        $sub->assertSeeHtml('data-remove-tag="'.$tag->id.'"');

        $client = $this->listPage($this->userOfType(UserType::Client, $project), $project)->set('incompleteOnly', false);
        $clientHtml = $client->html();
        $this->assertSame(5, substr_count($clientHtml, 'data-inline-edit='));
        $this->assertSame(2, substr_count($clientHtml, 'data-inline-edit="due_on"'));
        $this->assertSame(2, substr_count($clientHtml, 'data-inline-edit="priority"'));
        $this->assertSame(1, substr_count($clientHtml, 'data-inline-edit="assignees"'));
        $this->assertSame(2, substr_count($clientHtml, 'data-row-actions="due_on assignees priority tags comment files"'));
        $client->assertSeeHtml('data-remove-tag="'.$tag->id.'"')
            ->assertSeeHtml('data-toolbar-field="priority"')
            ->assertDontSeeHtml('data-toolbar-field="status"')
            ->assertDontSeeHtml('data-toolbar-field="estimated_minutes"')
            ->assertDontSee('Log time');
    }

    public function test_a_change_from_the_editor_re_renders_the_row(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = User::factory()->admin()->create();
        $page = $this->listPage($admin, $project)->assertSeeHtml('aria-label="Priority: Medium"');

        $this->editor($admin, $project)
            ->call('open', $task->id, 'priority')
            ->call('setPriority', TaskPriority::Low->value)
            ->assertDispatched('task-updated', taskId: $task->id);

        $page->dispatch('task-updated', taskId: $task->id)
            ->assertSeeHtml('aria-label="Priority: Low"')
            ->assertDontSeeHtml('aria-label="Priority: Medium"');
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function viewerTypes(): array
    {
        return [
            'admin' => [UserType::Admin],
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('viewerTypes')]
    public function test_the_list_runs_the_same_number_of_queries_however_many_rows_it_shows(UserType $type): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $viewer = $this->userOfType($type, $project);
        $assignee = $this->userOfType(UserType::Subcontractor, $project);
        $this->addDetailedTasks($list, $assignee, 1);

        $fewRowsQueries = $this->countListQueries($viewer, $project);

        $this->addDetailedTasks($list, $assignee, 5);

        $this->assertSame($fewRowsQueries, $this->countListQueries($viewer, $project));
    }

    /**
     * Add the given number of tasks per status, each due, with an assignee, a tag, a comment and a file.
     */
    private function addDetailedTasks(TaskList $list, User $assignee, int $perStatus): void
    {
        foreach (TaskStatus::cases() as $status) {
            Task::factory()->for($list)->count($perStatus)->create(['status' => $status, 'due_on' => '2026-12-01'])->each(function (Task $task) use ($assignee): void {
                $task->assignees()->attach($assignee);
                $task->tags()->attach(Tag::factory()->create());
                Comment::factory()->for($task)->subcontractorSide()->create();
                Attachment::factory()->for($task)->forAudience(AttachmentAudience::Subcontractor)->create();
            });
        }
    }

    private function countListQueries(User $viewer, Project $project): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($viewer)->get(route('projects.show', [$project, 'incomplete' => 0]))->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
