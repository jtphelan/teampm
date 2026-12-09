<?php

namespace Tests\Feature\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskDetailTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_client_never_receives_the_subcontractor_description(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskWithCanaries($project);
        $client = $this->userOfType(UserType::Client, $project);

        $page = $this->actingAs($client)->get(route('projects.tasks.show', [$project, $task]));
        $panel = Livewire::actingAs($client)->test('tasks.panel', ['project' => $project])->call('open', $task->id);
        $detail = Livewire::actingAs($client)->test('tasks.detail', ['task' => $task]);

        $page->assertOk()->assertSee('CLIENT-SECRET-123')->assertDontSee('SUB-SECRET-123');
        $panel->assertSee('CLIENT-SECRET-123')->assertDontSee('SUB-SECRET-123');
        $this->assertStringNotContainsString('SUB-SECRET-123', (string) json_encode($panel->snapshot));
        $detail->assertDontSee('SUB-SECRET-123')->assertDontSee('ubcontractor');
        $this->assertStringNotContainsString('SUB-SECRET-123', (string) json_encode($detail->snapshot));
    }

    public function test_subcontractor_never_receives_the_client_description(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskWithCanaries($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $page = $this->actingAs($subcontractor)->get(route('projects.tasks.show', [$project, $task]));
        $panel = Livewire::actingAs($subcontractor)->test('tasks.panel', ['project' => $project])->call('open', $task->id);
        $detail = Livewire::actingAs($subcontractor)->test('tasks.detail', ['task' => $task]);

        $page->assertOk()->assertSee('SUB-SECRET-123')->assertDontSee('CLIENT-SECRET-123');
        $panel->assertSee('SUB-SECRET-123')->assertDontSee('CLIENT-SECRET-123');
        $this->assertStringNotContainsString('CLIENT-SECRET-123', (string) json_encode($panel->snapshot));
        $detail->assertDontSee('CLIENT-SECRET-123');
        $this->assertStringNotContainsString('CLIENT-SECRET-123', (string) json_encode($detail->snapshot));
    }

    public function test_admin_sees_both_descriptions_in_side_tabs(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskWithCanaries($project);

        $detail = Livewire::actingAs(User::factory()->admin()->create())->test('tasks.detail', ['task' => $task]);

        $detail->assertSeeInOrder(['Client', 'Subcontractor', 'CLIENT-SECRET-123', 'SUB-SECRET-123']);
    }

    /**
     * @return array<string, array{UserType, string}>
     */
    public static function otherSideDescriptions(): array
    {
        return [
            'client editing the subcontractor description' => [UserType::Client, 'subcontractor'],
            'subcontractor editing the client description' => [UserType::Subcontractor, 'client'],
        ];
    }

    #[DataProvider('otherSideDescriptions')]
    public function test_editing_the_other_sides_description_returns_404_and_loads_nothing(UserType $type, string $side): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $task = $this->taskWithCanaries($project, creator: $viewer);

        $detail = Livewire::actingAs($viewer)->test('tasks.detail', ['task' => $task])->call('editDescription', $side);

        $detail->assertNotFound();
        $this->assertSame('', Livewire::actingAs($viewer)->test('tasks.detail', ['task' => $task])->get('descriptionDraft'));
    }

    /**
     * @return array<string, array{UserType, string, string}>
     */
    public static function creatorsOwnSide(): array
    {
        return [
            'client' => [UserType::Client, 'client', 'client_description'],
            'subcontractor' => [UserType::Subcontractor, 'subcontractor', 'subcontractor_description'],
        ];
    }

    #[DataProvider('creatorsOwnSide')]
    public function test_creators_edit_the_title_and_their_own_sides_description(UserType $type, string $side, string $column): void
    {
        $project = Project::factory()->create();
        $creator = $this->userOfType($type, $project);
        $task = $this->taskWithCanaries($project, creator: $creator);

        $detail = Livewire::actingAs($creator)->test('tasks.detail', ['task' => $task])
            ->set('title', 'Renamed by the creator')
            ->call('editDescription', $side)
            ->set('descriptionDraft', '<p>Updated <script>alert(1)</script>notes</p>')
            ->call('saveDescription');

        $detail->assertHasNoErrors()->assertSet('editingSide', null)->assertDispatched('task-updated', taskId: $task->id);
        $task->refresh();
        $this->assertSame('Renamed by the creator', $task->title);
        $this->assertSame('<p>Updated notes</p>', $task->getAttribute($column));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function subcontractorStatuses(): array
    {
        return [
            'in progress' => [TaskStatus::InProgress->value],
            'qa' => [TaskStatus::QualityAssurance->value],
        ];
    }

    #[DataProvider('subcontractorStatuses')]
    public function test_subcontractor_moves_the_status_and_announces_the_change(string $status): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $detail = Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->test('tasks.detail', ['task' => $task])
            ->set('status', $status);

        $detail->assertHasNoErrors()->assertDispatched('task-updated', taskId: $task->id);
        $this->assertSame($status, $task->refresh()->status->value);
    }

    public function test_subcontractor_status_options_leave_out_completed(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $detail = Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))->test('tasks.detail', ['task' => $task]);

        $detail
            ->assertSeeHtml('value="qa"')
            ->assertDontSeeHtml('value="completed"')
            ->assertDontSeeHtml('data-test="task-complete-toggle"');
    }

    public function test_subcontractor_cannot_complete_a_task(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->inProgress()->create();

        $detail = Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->test('tasks.detail', ['task' => $task])
            ->set('status', TaskStatus::Completed->value);

        $detail->assertForbidden();
        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function fieldsSubcontractorsCannotChange(): array
    {
        return [
            'title of a task they did not create' => ['title', 'Renamed'],
            'priority' => ['priority', (string) TaskPriority::High->value],
            'due date' => ['dueOn', '2026-12-24'],
            'estimate' => ['estimateHours', '3'],
            'hidden from clients' => ['hiddenFrom.client', true],
            'hidden from subcontractors' => ['hiddenFrom.subcontractor', true],
        ];
    }

    #[DataProvider('fieldsSubcontractorsCannotChange')]
    public function test_subcontractor_cannot_change_fields_beyond_status(string $property, mixed $value): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Original']);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $before = $task->only(['title', 'priority', 'due_on', 'estimated_minutes', 'hidden_from_clients', 'hidden_from_subcontractors']);

        $detail = Livewire::actingAs($subcontractor)->test('tasks.detail', ['task' => $task])->set($property, $value);

        $detail->assertForbidden();
        $task->refresh();
        $this->assertEquals($before, $task->only(array_keys($before)));
    }

    public function test_subcontractor_cannot_edit_the_description_of_a_task_they_did_not_create(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskWithCanaries($project);

        $detail = Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->test('tasks.detail', ['task' => $task])
            ->call('editDescription', 'subcontractor');

        $detail->assertForbidden();
    }

    public function test_client_cannot_change_the_status(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['creator_id' => $client->id]);

        $detail = Livewire::actingAs($client)->test('tasks.detail', ['task' => $task])->set('status', TaskStatus::InProgress->value);

        $detail->assertForbidden();
        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
    }

    /**
     * @return array<string, array{string, string, string, mixed}>
     */
    public static function adminFieldChanges(): array
    {
        return [
            'title' => ['title', '  Launch plan  ', 'title', 'Launch plan'],
            'status' => ['status', TaskStatus::QualityAssurance->value, 'status', TaskStatus::QualityAssurance],
            'priority' => ['priority', (string) TaskPriority::High->value, 'priority', TaskPriority::High],
            'due date' => ['dueOn', '2026-12-24', 'due_on', '2026-12-24'],
            'estimate' => ['estimateHours', '3', 'estimated_minutes', 180],
        ];
    }

    #[DataProvider('adminFieldChanges')]
    public function test_admin_field_changes_persist_and_dispatch_task_updated(string $property, string $value, string $column, mixed $expected): void
    {
        $task = Task::factory()->create();

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set($property, $value);

        $detail->assertHasNoErrors()->assertDispatched('task-updated', taskId: $task->id);
        $stored = $task->refresh()->getAttribute($column);
        $this->assertSame($expected, $column === 'due_on' ? $stored?->format('Y-m-d') : $stored);
    }

    public function test_admin_estimate_combines_hours_and_minutes(): void
    {
        $task = Task::factory()->create();

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('estimateHours', '1')
            ->set('estimateMinutes', '30');

        $detail->assertHasNoErrors()->assertSet('estimateHours', '1')->assertSet('estimateMinutes', '30');
        $this->assertSame(90, $task->refresh()->estimated_minutes);
    }

    public function test_admin_invalid_estimate_minutes_are_rejected(): void
    {
        $task = Task::factory()->create(['estimated_minutes' => 45]);

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('estimateMinutes', '75');

        $detail->assertHasErrors(['estimateMinutes' => 'max'])->assertNotDispatched('task-updated');
        $this->assertSame(45, $task->refresh()->estimated_minutes);
    }

    public function test_admin_blank_title_is_rejected(): void
    {
        $task = Task::factory()->create(['title' => 'Keep me']);

        $detail = Livewire::actingAs(User::factory()->admin()->create())->test('tasks.detail', ['task' => $task])->set('title', ' ');

        $detail->assertHasErrors('title')->assertNotDispatched('task-updated');
        $this->assertSame('Keep me', $task->refresh()->title);
    }

    public function test_admin_toggles_completion(): void
    {
        $this->freezeTime();
        $task = Task::factory()->inProgress()->create();
        $admin = User::factory()->admin()->create();

        $detail = Livewire::actingAs($admin)->test('tasks.detail', ['task' => $task])->call('toggleCompleted');

        $detail->assertSet('status', TaskStatus::Completed->value)->assertDispatched('task-updated', taskId: $task->id);
        $this->assertSame(TaskStatus::Completed, $task->refresh()->status);
        $this->assertSame(now()->toDateTimeString(), $task->completed_at?->toDateTimeString());

        $detail->call('toggleCompleted');

        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
        $this->assertNull($task->completed_at);
    }

    public function test_admin_tags_sync_and_dispatch_task_updated(): void
    {
        $task = Task::factory()->create();
        [$design, $copy] = Tag::factory()->count(2)->create();

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('tagIds', [(string) $design->id, (string) $copy->id]);

        $detail->assertHasNoErrors()->assertDispatched('task-updated', taskId: $task->id);
        $this->assertEqualsCanonicalizing([$design->id, $copy->id], $task->tags()->pluck('tags.id')->all());
    }

    public function test_admin_assignees_sync_and_dispatch_task_updated(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('assigneeIds', [(string) $client->id, (string) $subcontractor->id]);

        $detail->assertHasNoErrors()->assertDispatched('task-updated', taskId: $task->id);
        $this->assertEqualsCanonicalizing([$client->id, $subcontractor->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_admin_assigning_someone_who_cannot_view_the_task_is_rejected(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('assigneeIds', [(string) $subcontractor->id]);

        $detail->assertHasErrors('assigneeIds')->assertSet('assigneeIds', [])->assertNotDispatched('task-updated');
        $this->assertSame(0, $task->assignees()->count());
    }

    public function test_admin_assignee_options_leave_out_people_who_cannot_view_the_task(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();
        $project->members()->attach([
            User::factory()->client($project->company)->create(['name' => 'Casey Member'])->id,
            User::factory()->subcontractor()->create(['name' => 'Sam Hidden'])->id,
            User::factory()->client($project->company)->deactivated()->create(['name' => 'Dana Deactivated'])->id,
        ]);
        User::factory()->client($project->company)->create(['name' => 'Olive Outsider']);

        $detail = Livewire::actingAs(User::factory()->admin()->create(['name' => 'Avery Admin']))->test('tasks.detail', ['task' => $task]);

        $detail->assertSee(['Avery Admin', 'Casey Member'])
            ->assertDontSee('Sam Hidden')
            ->assertDontSee('Dana Deactivated')
            ->assertDontSee('Olive Outsider');
    }

    public function test_client_sees_admin_and_client_assignees_but_no_subcontractor_names(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $colleague = $this->userOfType(UserType::Client, $project);
        $colleague->update(['name' => 'Casey Colleague']);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $subcontractor->update(['name' => 'Sam Subcontractor']);
        $task->assignees()->attach([$admin->id, $colleague->id, $subcontractor->id]);

        $detail = Livewire::actingAs($client)->test('tasks.detail', ['task' => $task]);

        $detail->assertSee(['Avery Admin', 'Casey Colleague'])
            ->assertDontSee('Sam Subcontractor')
            ->assertSet('assigneeIds', [(string) $admin->id, (string) $colleague->id]);
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdminTypes')]
    public function test_member_assigns_and_tags_a_task_someone_else_created_and_the_other_side_stays_assigned(UserType $type): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $member = $this->userOfType($type, $project);
        $otherSide = $this->userOfType($type === UserType::Client ? UserType::Subcontractor : UserType::Client, $project);
        $task->assignees()->attach($otherSide);
        $tag = Tag::factory()->create();

        $detail = Livewire::actingAs($member)
            ->test('tasks.detail', ['task' => $task])
            ->assertSet('assigneeIds', [])
            ->set('assigneeIds', [(string) $member->id])
            ->assertHasNoErrors()
            ->assertDispatched('task-updated', taskId: $task->id)
            ->set('tagIds', [(string) $tag->id])
            ->assertHasNoErrors();

        $this->assertEqualsCanonicalizing([$member->id, $otherSide->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame([$tag->id], $task->tags()->pluck('tags.id')->all());

        $detail->set('assigneeIds', [(string) $otherSide->id])->assertHasErrors('assigneeIds');

        $this->assertEqualsCanonicalizing([$member->id, $otherSide->id], $task->assignees()->pluck('users.id')->all());
    }

    /**
     * @return array<string, array{int, string|null, bool}>
     */
    public static function dueDates(): array
    {
        return [
            'open, due yesterday' => [-1, null, true],
            'open, due today' => [0, null, false],
            'completed, due yesterday' => [-1, 'completed', false],
        ];
    }

    #[DataProvider('dueDates')]
    public function test_the_due_date_is_marked_overdue_once_an_open_task_is_past_it(int $daysFromToday, ?string $state, bool $overdue): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))
            ->when($state !== null, fn ($factory) => $factory->{$state}())
            ->create(['due_on' => now()->addDays($daysFromToday)]);
        $viewer = User::factory()->admin()->create(['timezone' => 'UTC']);

        $detail = Livewire::actingAs($viewer)->test('tasks.detail', ['task' => $task]);

        $detail->assertSeeHtml('data-test="task-due-on"');
        $overdue ? $detail->assertSeeHtml('data-overdue') : $detail->assertDontSeeHtml('data-overdue');
    }

    public function test_client_sets_the_priority_and_due_date_of_a_task_someone_else_created(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        Livewire::actingAs($this->userOfType(UserType::Client, $project))
            ->test('tasks.detail', ['task' => $task])
            ->set('priority', (string) TaskPriority::High->value)
            ->set('dueOn', '2026-12-24')
            ->assertHasNoErrors();

        $task->refresh();
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
    }

    public function test_admin_hiding_a_task_from_subcontractors_unassigns_them(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach($subcontractor);

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->set('hiddenFrom.subcontractor', true);

        $detail->assertSet('assigneeIds', [])->assertDispatched('task-updated', taskId: $task->id);
        $this->assertTrue($task->refresh()->hidden_from_subcontractors);
        $this->assertFalse($task->hidden_from_clients);
        $this->assertSame(0, $task->assignees()->count());
    }

    public function test_admin_edits_the_subcontractor_description(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskWithCanaries($project);

        $detail = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.detail', ['task' => $task])
            ->call('editDescription', 'subcontractor')
            ->assertSet('descriptionDraft', '<p>SUB-SECRET-123</p>')
            ->assertSet('descriptionTab', 'subcontractor')
            ->set('descriptionDraft', '<p>Revised brief</p>')
            ->call('saveDescription');

        $detail->assertSet('editingSide', null)->assertDispatched('task-updated', taskId: $task->id);
        $this->assertSame('<p>Revised brief</p>', $task->refresh()->subcontractor_description);
        $this->assertSame('<p>CLIENT-SECRET-123</p>', $task->client_description);
    }

    public function test_admin_deletes_the_task_and_closes_the_panel(): void
    {
        $task = Task::factory()->create();

        $detail = Livewire::actingAs(User::factory()->admin()->create())->test('tasks.detail', ['task' => $task])->call('deleteTask');

        $detail
            ->assertDispatched('task-updated', taskId: $task->id)
            ->assertDispatched('task-deleted', taskId: $task->id)
            ->assertSee('This task is no longer available.');
        $this->assertSoftDeleted($task);
    }

    public function test_client_cannot_delete_a_task(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['creator_id' => $client->id]);

        $detail = Livewire::actingAs($client)->test('tasks.detail', ['task' => $task])->call('deleteTask');

        $detail->assertForbidden()->assertNotDispatched('task-deleted');
        $this->assertNotSoftDeleted($task);
    }

    public function test_changes_to_a_task_hidden_since_it_was_opened_return_404(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $detail = Livewire::actingAs($subcontractor)->test('tasks.detail', ['task' => $task]);
        $task->forceFill(['hidden_from_subcontractors' => true])->save();

        $detail->set('status', TaskStatus::InProgress->value);

        $detail->assertNotFound();
        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
    }

    /**
     * A task whose descriptions carry one canary per side.
     */
    private function taskWithCanaries(Project $project, ?User $creator = null): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create([
            'client_description' => '<p>CLIENT-SECRET-123</p>',
            'subcontractor_description' => '<p>SUB-SECRET-123</p>',
            'creator_id' => $creator?->id ?? User::factory()->admin(),
        ]);
    }
}
