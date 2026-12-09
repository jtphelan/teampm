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
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectTaskListTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $params
     */
    private function listPage(User $viewer, Project $project, array $params = []): Testable
    {
        return Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $project, ...$params]);
    }

    /**
     * A project with one shared list, tasks hidden from each side, a list hidden from each side, and a shared task
     * assigned to one person of every type, with comments and files on both sides.
     *
     * @return array{project: Project, list: TaskList, shared: Task}
     */
    private function sideSplitProject(): array
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep', 'position' => 0]);
        TaskList::factory()->for($project)->hiddenFromClients()->create(['name' => 'Sub workshop', 'position' => 1]);
        TaskList::factory()->for($project)->hiddenFromSubcontractors()->create(['name' => 'Client lounge', 'position' => 2]);

        $shared = Task::factory()->for($list)->create(['title' => 'Draft the press release', 'position' => 0]);
        Task::factory()->for($list)->hiddenFromClients()->create(['title' => 'Price the subcontract', 'position' => 1]);
        Task::factory()->for($list)->hiddenFromSubcontractors()->create(['title' => 'Approve the budget', 'position' => 2]);

        $client = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $sub = User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor']);
        $project->members()->attach([$client->id, $sub->id]);
        $shared->assignees()->attach([User::factory()->admin()->create(['name' => 'Avery Admin'])->id, $client->id, $sub->id]);

        Comment::factory()->for($shared)->clientSide()->count(2)->create();
        Comment::factory()->for($shared)->subcontractorSide()->count(3)->create();
        Attachment::factory()->for($shared)->forAudience(AttachmentAudience::Client)->create();
        Attachment::factory()->for($shared)->forAudience(AttachmentAudience::Subcontractor)->count(4)->create();
        Attachment::factory()->for($shared)->forAudience(AttachmentAudience::Both)->create();

        return ['project' => $project, 'list' => $list, 'shared' => $shared];
    }

    public function test_client_html_has_no_task_list_or_assignee_hidden_from_clients(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertSee(['Launch prep', 'Client lounge', 'Draft the press release', 'Approve the budget', 'Avery Admin', 'Casey Client'])
            ->assertDontSee('Sub workshop')
            ->assertDontSee('Price the subcontract')
            ->assertDontSee('Sam Subcontractor')
            ->assertDontSee('Hidden from');
    }

    public function test_subcontractor_html_has_no_task_list_or_assignee_hidden_from_subcontractors(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertSee(['Launch prep', 'Sub workshop', 'Draft the press release', 'Price the subcontract', 'Avery Admin', 'Sam Subcontractor'])
            ->assertDontSee('Client lounge')
            ->assertDontSee('Approve the budget')
            ->assertDontSee('Casey Client')
            ->assertDontSee('Hidden from');
    }

    public function test_task_counts_comment_counts_and_file_counts_are_scoped_to_the_viewers_side(): void
    {
        ['project' => $project, 'list' => $list] = $this->sideSplitProject();

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->assertSeeHtml('data-test="task-count-'.$list->id.'">2</')
            ->assertSeeHtml('Comments:</span>2')
            ->assertSeeHtml('Files:</span>2');

        $this->listPage($this->userOfType(UserType::Subcontractor, $project), $project)
            ->assertSeeHtml('data-test="task-count-'.$list->id.'">2</')
            ->assertSeeHtml('Comments:</span>3')
            ->assertSeeHtml('Files:</span>5');

        $this->listPage(User::factory()->admin()->create(), $project)
            ->assertSeeHtml('data-test="task-count-'.$list->id.'">3</')
            ->assertSeeHtml('Comments:</span>5')
            ->assertSeeHtml('Files:</span>6');
    }

    public function test_admins_see_every_list_and_task_with_hidden_indicators(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->listPage(User::factory()->admin()->create(), $project)
            ->assertSee(['Sub workshop', 'Client lounge', 'Price the subcontract', 'Approve the budget', 'Sam Subcontractor', 'Casey Client'])
            ->assertSeeHtml('data-hidden-from="clients"')
            ->assertSeeHtml('data-hidden-from="subcontractors"');
    }

    public function test_task_rows_are_plain_flyout_links(): void
    {
        ['project' => $project, 'shared' => $shared] = $this->sideSplitProject();

        $html = $this->listPage(User::factory()->admin()->create(), $project)->html();

        $this->assertMatchesRegularExpression(
            '#<a\s+href="'.preg_quote(route('projects.tasks.show', [$project, $shared]), '#').'"\s+data-task-link="'.$shared->id.'"\s+class="[^"]*"\s*>Draft the press release</a>#',
            $html,
        );
    }

    public function test_the_list_route_shows_only_that_list(): void
    {
        ['project' => $project, 'list' => $list] = $this->sideSplitProject();
        $other = TaskList::factory()->for($project)->create(['name' => 'Aftercare', 'position' => 3]);
        Task::factory()->for($other)->create(['title' => 'Send the thank-you notes']);

        $this->listPage(User::factory()->admin()->create(), $project, ['taskList' => $list])
            ->assertSee(['Launch prep', 'Draft the press release'])
            ->assertDontSee('Send the thank-you notes')
            ->assertDontSeeHtml('data-task-list="'.$other->id.'"');
    }

    public function test_title_search_never_matches_descriptions(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create(['title' => 'Order scaffolding', 'client_description' => '<p>Nothing here</p>']);
        Task::factory()->for($list)->create([
            'title' => 'Book the crane',
            'client_description' => '<p>Mentions scaffolding</p>',
            'subcontractor_description' => '<p>Also scaffolding</p>',
        ]);

        $this->listPage(User::factory()->admin()->create(), $project)
            ->set('search', 'scaffold')
            ->assertSee('Order scaffolding')
            ->assertDontSee('Book the crane');
    }

    public function test_status_priority_and_tag_filters_narrow_the_rows(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $design = Tag::factory()->create(['name' => 'Design']);
        Task::factory()->for($list)->inProgress()->create(['title' => 'Underway task']);
        Task::factory()->for($list)->priority(TaskPriority::High)->create(['title' => 'Urgent task']);
        Task::factory()->for($list)->create(['title' => 'Tagged task'])->tags()->attach($design);

        $page = $this->listPage(User::factory()->admin()->create(), $project);

        $page->set('status', TaskStatus::InProgress->value)
            ->assertSee('Underway task')->assertDontSee('Urgent task')->assertDontSee('Tagged task');

        $page->set('status', '')->set('priority', (string) TaskPriority::High->value)
            ->assertSee('Urgent task')->assertDontSee('Underway task')->assertDontSee('Tagged task');

        $page->set('priority', '')->set('tag', (string) $design->id)
            ->assertSee('Tagged task')->assertDontSee('Underway task')->assertDontSee('Urgent task');
    }

    public function test_the_tag_filter_lists_only_tags_on_tasks_the_viewer_can_see(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create()->tags()->attach(Tag::factory()->create(['name' => 'Shared tag']));
        Task::factory()->for($list)->hiddenFromClients()->create()->tags()->attach(Tag::factory()->create(['name' => 'Sub-only tag']));

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->assertSee('Shared tag')
            ->assertDontSee('Sub-only tag');
    }

    public function test_assignee_filter_for_me_and_unassigned_ignores_people_the_viewer_cannot_see(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        Task::factory()->for($list)->create(['title' => 'Mine'])->assignees()->attach($client);
        Task::factory()->for($list)->create(['title' => 'Only a sub on it'])->assignees()->attach($sub);
        Task::factory()->for($list)->create(['title' => 'Nobody on it']);

        $this->listPage($client, $project)
            ->set('assignee', 'me')
            ->assertSee('Mine')->assertDontSee('Only a sub on it')->assertDontSee('Nobody on it')
            ->set('assignee', 'unassigned')
            ->assertSee('Only a sub on it')->assertSee('Nobody on it')->assertDontSee('Mine');

        $this->listPage(User::factory()->admin()->create(), $project)
            ->set('assignee', 'unassigned')
            ->assertSee('Nobody on it')->assertDontSee('Only a sub on it')->assertDontSee('Mine');
    }

    public function test_completed_tasks_are_tucked_behind_a_per_list_toggle_by_default(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create(['title' => 'Open task']);
        Task::factory()->for($list)->completed()->count(2)->sequence(['title' => 'Finished one'], ['title' => 'Finished two'])->create();
        Task::factory()->for($list)->hiddenFromClients()->completed()->create(['title' => 'Finished for subs']);

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->assertSee('Open task')
            ->assertDontSee('Finished one')
            ->assertSee('Show 2 completed tasks')
            ->call('toggleCompletedTasks', $list->id)
            ->assertSee(['Finished one', 'Finished two', 'Hide completed tasks'])
            ->assertDontSee('Finished for subs')
            ->call('toggleCompletedTasks', $list->id)
            ->assertDontSee('Finished one')
            ->set('incompleteOnly', false)
            ->assertSee(['Open task', 'Finished one', 'Finished two'])
            ->assertDontSee('completed tasks');
    }

    public function test_filters_are_read_from_the_query_string(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create(['title' => 'Order scaffolding']);
        Task::factory()->for($list)->completed()->create(['title' => 'Book the crane']);

        Livewire::withQueryParams(['search' => 'crane', 'incomplete' => 'false'])
            ->actingAs(User::factory()->admin()->create())
            ->test('pages::projects.show', ['project' => $project])
            ->assertSet('search', 'crane')
            ->assertSet('incompleteOnly', false)
            ->assertSee('Book the crane')
            ->assertDontSee('Order scaffolding');
    }

    public function test_inline_client_task_ignores_injected_fields_and_starts_hidden_from_subcontractors(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->set('newTaskTitles.'.$list->id, 'Approve the logo')
            ->call('createTask', $list->id, ['hidden_from_subcontractors' => false, 'status' => 'completed'])
            ->assertHasNoErrors()
            ->assertSet('newTaskTitles', [])
            ->assertSee('Approve the logo');

        $task = Task::query()->sole();
        $this->assertSame('Approve the logo', $task->title);
        $this->assertTrue($task->hidden_from_subcontractors);
        $this->assertFalse($task->hidden_from_clients);
        $this->assertSame(TaskStatus::NotStarted, $task->status);
    }

    public function test_inline_subcontractor_task_starts_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();

        $this->listPage($this->userOfType(UserType::Subcontractor, $project), $project)
            ->set('newTaskTitles.'.$list->id, 'Order scaffolding')
            ->call('createTask', $list->id);

        $task = Task::query()->sole();
        $this->assertTrue($task->hidden_from_clients);
        $this->assertFalse($task->hidden_from_subcontractors);
    }

    public function test_inline_task_needs_a_title(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();

        $this->listPage(User::factory()->admin()->create(), $project)
            ->set('newTaskTitles.'.$list->id, '   ')
            ->call('createTask', $list->id)
            ->assertHasErrors('newTaskTitles.'.$list->id);

        $this->assertSame(0, Task::query()->count());
    }

    public function test_inline_task_in_a_list_hidden_from_the_viewer_gets_404(): void
    {
        $project = Project::factory()->create();
        $hiddenList = TaskList::factory()->for($project)->hiddenFromClients()->create();

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->set('newTaskTitles.'.$hiddenList->id, 'Sneaky')
            ->call('createTask', $hiddenList->id)
            ->assertNotFound();

        $this->assertSame(0, Task::query()->count());
    }

    public function test_admin_toggles_completion_from_the_circle(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $page = $this->listPage(User::factory()->admin()->create(), $project);

        $page->call('toggleComplete', $task->id);
        $this->assertSame(TaskStatus::Completed, $task->refresh()->status);

        $page->call('toggleComplete', $task->id);
        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
    }

    public function test_only_admins_get_the_clickable_completion_circle_and_others_are_forbidden(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        foreach ([UserType::Client, UserType::Subcontractor] as $type) {
            $this->listPage($this->userOfType($type, $project), $project)
                ->assertDontSeeHtml('data-test="complete-task-'.$task->id.'"')
                ->call('toggleComplete', $task->id)
                ->assertForbidden();
        }

        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);

        $this->listPage(User::factory()->admin()->create(), $project)
            ->assertSeeHtml('data-test="complete-task-'.$task->id.'"');
    }

    public function test_admin_drags_a_task_into_another_list_relative_to_the_rows_on_screen(): void
    {
        $project = Project::factory()->create();
        $from = TaskList::factory()->for($project)->create(['position' => 0]);
        $to = TaskList::factory()->for($project)->create(['position' => 1]);
        $moving = Task::factory()->for($from)->create(['title' => 'Moving']);
        $first = Task::factory()->for($to)->create(['title' => 'First', 'position' => 0]);
        $done = Task::factory()->for($to)->completed()->create(['title' => 'Done', 'position' => 1]);
        $last = Task::factory()->for($to)->create(['title' => 'Last', 'position' => 2]);

        // With completed tasks tucked away the target list shows [First, Last]; dropping at 1 lands right after First.
        $this->listPage(User::factory()->admin()->create(), $project)
            ->call('sortTask', $moving->id, 1, $to->id)
            ->assertHasNoErrors();

        $this->assertSame(
            [$first->id, $moving->id, $done->id, $last->id],
            Task::query()->where('task_list_id', $to->id)->orderBy('position')->pluck('id')->all(),
        );
    }

    public function test_a_dragged_task_is_re_rendered_in_its_new_list_and_position(): void
    {
        $project = Project::factory()->create();
        $from = TaskList::factory()->for($project)->create(['position' => 0]);
        $to = TaskList::factory()->for($project)->create(['position' => 1]);
        $moving = Task::factory()->for($from)->create(['title' => 'Moving']);
        Task::factory()->for($to)->create(['title' => 'First', 'position' => 0]);
        Task::factory()->for($to)->create(['title' => 'Last', 'position' => 1]);

        $this->listPage(User::factory()->admin()->create(), $project)
            ->call('sortTask', $moving->id, 1, $to->id)
            ->assertSeeHtmlInOrder([
                'data-test="task-rows-'.$from->id.'"',
                'data-test="task-rows-'.$to->id.'"',
                'First',
                'Moving',
                'Last',
            ]);
    }

    public function test_a_task_dropped_on_top_goes_before_the_first_row_on_screen_and_into_an_empty_list_last(): void
    {
        $project = Project::factory()->create();
        $from = TaskList::factory()->for($project)->create(['position' => 0]);
        $to = TaskList::factory()->for($project)->create(['position' => 1]);
        $empty = TaskList::factory()->for($project)->create(['position' => 2]);
        $moving = Task::factory()->for($from)->create();
        $done = Task::factory()->for($to)->completed()->create(['position' => 0]);
        $first = Task::factory()->for($to)->create(['position' => 1]);
        $admin = User::factory()->admin()->create();

        $this->listPage($admin, $project)->call('sortTask', $moving->id, 0, $to->id);

        $this->assertSame(
            [$done->id, $moving->id, $first->id],
            Task::query()->where('task_list_id', $to->id)->orderBy('position')->pluck('id')->all(),
        );

        $this->listPage($admin, $project)->call('sortTask', $first->id, 0, $empty->id);

        $this->assertSame($empty->id, $first->refresh()->task_list_id);
        $this->assertSame(0, $first->position);
    }

    public function test_members_are_forbidden_from_dragging_tasks_and_lists(): void
    {
        $project = Project::factory()->create();
        $first = TaskList::factory()->for($project)->create(['name' => 'First', 'position' => 0]);
        $second = TaskList::factory()->for($project)->create(['name' => 'Second', 'position' => 1]);
        $task = Task::factory()->for($first)->create();

        foreach ([UserType::Client, UserType::Subcontractor] as $type) {
            $member = $this->userOfType($type, $project);

            $this->listPage($member, $project)
                ->assertDontSeeHtml('wire:sort')
                ->call('sortTask', $task->id, 0, $second->id)
                ->assertForbidden();

            $this->listPage($member, $project)->call('sortList', $second->id, 0)->assertForbidden();
        }

        $this->assertSame($first->id, $task->refresh()->task_list_id);
        $this->assertSame(['First', 'Second'], $project->taskLists()->pluck('name')->all());
    }

    public function test_admin_reorders_lists_by_dragging(): void
    {
        $project = Project::factory()->create();
        TaskList::factory()->for($project)->create(['name' => 'First', 'position' => 0]);
        $second = TaskList::factory()->for($project)->create(['name' => 'Second', 'position' => 1]);

        $this->listPage(User::factory()->admin()->create(), $project)
            ->assertSeeHtml('wire:sort="sortList"')
            ->call('sortList', $second->id, 0);

        $this->assertSame(['Second', 'First'], $project->taskLists()->pluck('name')->all());
    }

    public function test_admin_creates_edits_hides_and_deletes_lists(): void
    {
        $project = Project::factory()->create();
        $page = $this->listPage(User::factory()->admin()->create(), $project);

        $page->call('startCreatingList')
            ->set('listName', 'Launch prep')
            ->set('listDescription', 'Everything before go-live')
            ->call('saveList')
            ->assertHasNoErrors()
            ->assertSee('Launch prep');

        $list = TaskList::query()->sole();
        $this->assertSame('Everything before go-live', $list->description);

        $page->call('editList', $list->id)
            ->assertSet('listName', 'Launch prep')
            ->set('listName', 'Go-live')
            ->call('saveList')
            ->assertSee('Go-live');
        $this->assertSame('Go-live', $list->refresh()->name);

        $page->call('toggleListHidden', $list->id, 'hidden_from_clients');
        $this->assertTrue($list->refresh()->hidden_from_clients);

        $page->call('deleteList', $list->id);
        $this->assertModelMissing($list);
    }

    public function test_deleting_a_list_that_still_has_tasks_fails(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create();

        $this->listPage(User::factory()->admin()->create(), $project)
            ->call('deleteList', $list->id)
            ->assertForbidden();

        $this->assertModelExists($list);
    }

    public function test_members_cannot_manage_lists(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep']);

        foreach ([UserType::Client, UserType::Subcontractor] as $type) {
            $member = $this->userOfType($type, $project);

            $this->listPage($member, $project)
                ->assertDontSee('List actions')
                ->assertDontSee('Add task list')
                ->call('startCreatingList')
                ->assertForbidden();

            $this->listPage($member, $project)->call('editList', $list->id)->assertForbidden();
            $this->listPage($member, $project)->call('toggleListHidden', $list->id, 'hidden_from_clients')->assertForbidden();
            $this->listPage($member, $project)->call('deleteList', $list->id)->assertForbidden();
        }

        $this->assertSame('Launch prep', $list->refresh()->name);
        $this->assertFalse($list->hidden_from_clients);
        $this->assertModelExists($list);
    }

    public function test_task_updated_event_re_renders_the_rows(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Old title']);
        $page = $this->listPage(User::factory()->admin()->create(), $project)->assertSee('Old title');

        $task->update(['title' => 'New title']);

        $page->dispatch('task-updated', taskId: $task->id)
            ->assertSee('New title')
            ->assertDontSee('Old title');
    }

    public function test_overdue_open_tasks_are_marked_but_completed_ones_are_not(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $late = Task::factory()->for($list)->create(['due_on' => now()->subDays(2)]);
        Task::factory()->for($list)->completed()->create(['due_on' => now()->subDays(2)]);
        Task::factory()->for($list)->create(['due_on' => now()->addDay()]);

        $html = $this->listPage(User::factory()->admin()->create(), $project)
            ->set('incompleteOnly', false)
            ->html();

        $this->assertSame(1, substr_count($html, 'data-overdue'));
        $this->assertSame(3, substr_count($html, 'data-test="due-on"'));
        $this->assertStringContainsString('datetime="'.$late->due_on?->toDateString().'"', $html);
    }

    public function test_empty_project_shows_an_empty_state(): void
    {
        $project = Project::factory()->create();

        $this->listPage($this->userOfType(UserType::Client, $project), $project)
            ->assertSee('This project has no task lists yet.');
    }

    /**
     * Livewire's generated keys drift between a full page load and later updates, so without an explicit key every
     * change re-mounted the flyout and lost its state (an expanded history, the comment tab).
     */
    public function test_re_rendering_after_a_change_keeps_the_open_flyout(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $page = $this->listPage(User::factory()->admin()->create(), $project, ['task' => $task]);
        $panel = $page->snapshot['memo']['children']['task-panel'] ?? null;

        $page->dispatch('task-updated', taskId: $task->id);

        $this->assertNotNull($panel);
        $this->assertSame($panel, $page->snapshot['memo']['children']['task-panel'] ?? null);
    }
}
