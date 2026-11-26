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

class ProjectBoardTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $params
     */
    private function board(User $viewer, Project $project, array $params = []): Testable
    {
        return Livewire::withQueryParams(['view' => 'board'])
            ->actingAs($viewer)
            ->test('pages::projects.show', ['project' => $project, ...$params]);
    }

    /**
     * A project with a shared list and a list hidden from each side, a task hidden from each side in the shared list,
     * and a shared task assigned to one person of every type with comments on both sides.
     *
     * Not started: Weld the frame (sub-only list), Pick the carpet (client-only list). In progress: Draft the press
     * release (shared). QA: Price the subcontract (hidden from clients). Completed: Approve the budget (hidden from subs).
     *
     * @return array{project: Project, list: TaskList, shared: Task}
     */
    private function sideSplitProject(): array
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep', 'position' => 0]);
        $subList = TaskList::factory()->for($project)->hiddenFromClients()->create(['name' => 'Sub workshop', 'position' => 1]);
        $clientList = TaskList::factory()->for($project)->hiddenFromSubcontractors()->create(['name' => 'Client lounge', 'position' => 2]);

        $shared = Task::factory()->for($list)->inProgress()->create(['title' => 'Draft the press release']);
        Task::factory()->for($list)->hiddenFromClients()->inQualityAssurance()->create(['title' => 'Price the subcontract']);
        Task::factory()->for($list)->hiddenFromSubcontractors()->completed()->create(['title' => 'Approve the budget']);
        Task::factory()->for($subList)->create(['title' => 'Weld the frame']);
        Task::factory()->for($clientList)->create(['title' => 'Pick the carpet']);

        $client = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $sub = User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor']);
        $project->members()->attach([$client->id, $sub->id]);
        $shared->assignees()->attach([User::factory()->admin()->create(['name' => 'Avery Admin'])->id, $client->id, $sub->id]);

        Comment::factory()->for($shared)->clientSide()->count(2)->create();
        Comment::factory()->for($shared)->subcontractorSide()->count(3)->create();

        return ['project' => $project, 'list' => $list, 'shared' => $shared];
    }

    public function test_client_board_has_no_task_list_or_assignee_hidden_from_clients(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('projects.show', [$project, 'view' => 'board']))
            ->assertOk()
            ->assertSee(['data-test="task-board"', 'Draft the press release', 'Approve the budget', 'Pick the carpet', 'Client lounge', 'Avery Admin', 'Casey Client'], false)
            ->assertDontSee('Price the subcontract')
            ->assertDontSee('Weld the frame')
            ->assertDontSee('Sub workshop')
            ->assertDontSee('Sam Subcontractor')
            ->assertDontSee('Hidden from');
    }

    public function test_subcontractor_board_has_no_task_list_or_assignee_hidden_from_subcontractors(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('projects.show', [$project, 'view' => 'board']))
            ->assertOk()
            ->assertSee(['data-test="task-board"', 'Draft the press release', 'Price the subcontract', 'Weld the frame', 'Sub workshop', 'Avery Admin', 'Sam Subcontractor'], false)
            ->assertDontSee('Approve the budget')
            ->assertDontSee('Pick the carpet')
            ->assertDontSee('Client lounge')
            ->assertDontSee('Casey Client')
            ->assertDontSee('Hidden from');
    }

    public function test_column_counts_and_comment_counts_are_scoped_to_the_viewers_side(): void
    {
        ['project' => $project] = $this->sideSplitProject();
        $counts = fn (int $notStarted, int $inProgress, int $qa, int $completed): array => [
            'data-test="board-count-not_started">'.$notStarted.'<',
            'data-test="board-count-in_progress">'.$inProgress.'<',
            'data-test="board-count-qa">'.$qa.'<',
            'data-test="board-count-completed">'.$completed.'<',
        ];

        $this->board($this->userOfType(UserType::Client, $project), $project)
            ->assertSeeHtmlInOrder($counts(1, 1, 0, 1))
            ->assertSeeHtml('Comments:</span>2');

        $this->board($this->userOfType(UserType::Subcontractor, $project), $project)
            ->assertSeeHtmlInOrder($counts(1, 1, 1, 0))
            ->assertSeeHtml('Comments:</span>3');

        $this->board(User::factory()->admin()->create(), $project)
            ->assertSeeHtmlInOrder($counts(2, 1, 1, 1))
            ->assertSeeHtml('Comments:</span>5');
    }

    public function test_admins_see_every_card_with_hidden_indicators(): void
    {
        ['project' => $project] = $this->sideSplitProject();

        $this->board(User::factory()->admin()->create(), $project)
            ->assertSee(['Price the subcontract', 'Approve the budget', 'Weld the frame', 'Pick the carpet', 'Sam Subcontractor', 'Casey Client'])
            ->assertSeeHtml('data-hidden-from="clients"')
            ->assertSeeHtml('data-hidden-from="subcontractors"');
    }

    public function test_cards_are_plain_flyout_links_under_their_status_with_the_list_name(): void
    {
        ['project' => $project, 'shared' => $shared] = $this->sideSplitProject();

        $page = $this->board(User::factory()->admin()->create(), $project)
            ->assertSeeHtmlInOrder(['data-test="board-cards-in_progress"', 'Draft the press release', 'Launch prep', 'data-test="board-cards-qa"']);

        $this->assertMatchesRegularExpression(
            '#<a\s+href="'.preg_quote(route('projects.tasks.show', [$project, $shared]), '#').'"\s+data-task-link="'.$shared->id.'"\s+class="[^"]*"\s*>Draft the press release</a>#',
            $page->html(),
        );
    }

    public function test_the_list_route_shows_only_that_lists_cards(): void
    {
        ['project' => $project, 'list' => $list] = $this->sideSplitProject();

        $this->board(User::factory()->admin()->create(), $project, ['taskList' => $list])
            ->assertSee(['Draft the press release', 'Price the subcontract', 'Approve the budget'])
            ->assertDontSee('Weld the frame')
            ->assertDontSee('Pick the carpet')
            ->assertDontSeeHtml('data-test="card-list"');
    }

    public function test_search_assignee_priority_and_tag_filters_narrow_the_cards_and_the_status_filter_is_ignored(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $admin = User::factory()->admin()->create();
        $design = Tag::factory()->create(['name' => 'Design']);
        Task::factory()->for($list)->create(['title' => 'Order scaffolding']);
        Task::factory()->for($list)->inProgress()->priority(TaskPriority::High)->create(['title' => 'Urgent task']);
        Task::factory()->for($list)->inQualityAssurance()->create(['title' => 'Tagged task'])->tags()->attach($design);
        Task::factory()->for($list)->completed()->create(['title' => 'My task'])->assignees()->attach($admin);

        $board = $this->board($admin, $project);

        $board->set('status', TaskStatus::InProgress->value)
            ->assertSee(['Order scaffolding', 'Urgent task', 'Tagged task', 'My task'])
            ->assertDontSeeHtml('wire:model.live="status"')
            ->assertDontSee('Clear filters');

        $board->set('search', 'scaffold')
            ->assertSee('Order scaffolding')->assertDontSee('Urgent task')->assertDontSee('Tagged task')->assertDontSee('My task');

        $board->set('search', '')->set('priority', (string) TaskPriority::High->value)
            ->assertSee('Urgent task')->assertDontSee('Order scaffolding')->assertDontSee('Tagged task');

        $board->set('priority', '')->set('tag', (string) $design->id)
            ->assertSee('Tagged task')->assertDontSee('Order scaffolding')->assertDontSee('Urgent task');

        $board->set('tag', '')->set('assignee', 'me')
            ->assertSee('My task')->assertDontSee('Order scaffolding')->assertDontSee('Tagged task')
            ->assertSeeHtml('data-test="board-count-not_started">0<');
    }

    public function test_the_completed_column_shows_the_25_most_recently_completed_and_links_to_all_of_them(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $admin = User::factory()->admin()->create();
        Task::factory()->for($list)->completed()->create(['title' => 'Oldest finished', 'completed_at' => now()->subDays(30)]);
        Task::factory()->for($list)->completed()->count(25)->sequence(fn ($sequence) => [
            'title' => 'Finished '.$sequence->index,
            'completed_at' => now()->subDays($sequence->index),
        ])->create();

        $this->board($admin, $project)
            ->set('search', 'finished')
            ->assertSee(['Finished 0', 'Finished 24', 'Show all 26 completed tasks'])
            ->assertDontSee('Oldest finished')
            ->assertSeeHtml('data-test="board-count-completed">26<')
            ->assertSeeHtml('href="'.e(route('projects.show', [$project, 'search' => 'finished', 'status' => 'completed'])).'"');

        Task::query()->where('title', 'Oldest finished')->sole()->delete();

        $this->board($admin, $project)
            ->assertSee('Finished 24')
            ->assertDontSeeHtml('data-test="show-all-completed"');
    }

    public function test_cards_are_ordered_by_list_then_due_date_with_undated_last(): void
    {
        $project = Project::factory()->create();
        $first = TaskList::factory()->for($project)->create(['position' => 0]);
        $second = TaskList::factory()->for($project)->create(['position' => 1]);
        Task::factory()->for($second)->create(['title' => 'Second list, due first', 'due_on' => '2026-12-01', 'position' => 0]);
        Task::factory()->for($first)->create(['title' => 'First list, undated', 'due_on' => null, 'position' => 0]);
        Task::factory()->for($first)->create(['title' => 'First list, due later', 'due_on' => '2026-12-20', 'position' => 1]);
        Task::factory()->for($first)->create(['title' => 'First list, due sooner', 'due_on' => '2026-12-10', 'position' => 2]);

        $this->board(User::factory()->admin()->create(), $project)
            ->assertSeeInOrder(['First list, due sooner', 'First list, due later', 'First list, undated', 'Second list, due first']);
    }

    public function test_clients_get_no_dragging(): void
    {
        $project = Project::factory()->create();
        Task::factory()->for(TaskList::factory()->for($project))->create();

        $this->board($this->userOfType(UserType::Client, $project), $project)
            ->assertSeeHtml('data-test="task-board"')
            ->assertDontSeeHtml('wire:sort')
            ->assertDontSeeHtml('data-board-handle');
    }

    public function test_subcontractors_drag_only_between_the_unfinished_columns(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $open = Task::factory()->for($list)->create();
        $done = Task::factory()->for($list)->completed()->create();

        $html = $this->board($this->userOfType(UserType::Subcontractor, $project), $project)->html();

        foreach (['not_started', 'in_progress', 'qa'] as $status) {
            $this->assertStringContainsString('wire:sort:group-id="'.$status.'"', $html);
        }

        $this->assertStringNotContainsString('wire:sort:group-id="completed"', $html);
        $this->assertStringContainsString('wire:sort:item="'.$open->id.'"', $html);
        $this->assertStringNotContainsString('wire:sort:item="'.$done->id.'"', $html);
        $this->assertSame(1, substr_count($html, 'wire:sort:handle'));
    }

    public function test_admins_drag_every_card_between_every_column(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $open = Task::factory()->for($list)->create();
        $done = Task::factory()->for($list)->completed()->create();

        $html = $this->board(User::factory()->admin()->create(), $project)->html();

        // Livewire binds wire:sort only when it comes before wire:sort:group on the element.
        $this->assertSame(4, substr_count($html, 'wire:sort="moveTaskOnBoard" wire:sort:group="board"'));
        $this->assertStringContainsString('wire:sort:group-id="completed"', $html);
        $this->assertStringContainsString('wire:sort:item="'.$open->id.'"', $html);
        $this->assertStringContainsString('wire:sort:item="'.$done->id.'"', $html);
        $this->assertSame(2, substr_count($html, 'wire:sort:handle'));
    }

    public function test_admin_moves_a_card_into_and_out_of_completed(): void
    {
        $this->freezeSecond();
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Moving card']);
        $board = $this->board(User::factory()->admin()->create(), $project);

        $board->call('moveTaskOnBoard', $task->id, 0, TaskStatus::Completed->value)
            ->assertNotDispatched('toast-show')
            ->assertSeeHtmlInOrder(['data-test="board-cards-completed"', 'Moving card']);

        $this->assertSame(TaskStatus::Completed, $task->refresh()->status);
        $this->assertEquals(now(), $task->completed_at);

        $board->call('moveTaskOnBoard', $task->id, 0, TaskStatus::InProgress->value)
            ->assertSeeHtmlInOrder(['data-test="board-cards-in_progress"', 'Moving card', 'data-test="board-cards-qa"']);

        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);
        $this->assertNull($task->completed_at);
    }

    public function test_subcontractor_moves_a_card_between_the_unfinished_columns(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $this->board($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('moveTaskOnBoard', $task->id, 0, TaskStatus::QualityAssurance->value)
            ->assertNotDispatched('toast-show');

        $this->assertSame(TaskStatus::QualityAssurance, $task->refresh()->status);
    }

    /**
     * @return array<string, array{UserType, TaskStatus, TaskStatus}>
     */
    public static function refusedMoves(): array
    {
        return [
            'client moving an open task' => [UserType::Client, TaskStatus::NotStarted, TaskStatus::InProgress],
            'client completing a task' => [UserType::Client, TaskStatus::QualityAssurance, TaskStatus::Completed],
            'subcontractor completing a task' => [UserType::Subcontractor, TaskStatus::QualityAssurance, TaskStatus::Completed],
            'subcontractor reopening a completed task' => [UserType::Subcontractor, TaskStatus::Completed, TaskStatus::InProgress],
        ];
    }

    #[DataProvider('refusedMoves')]
    public function test_a_forged_move_the_viewer_may_not_make_changes_nothing_and_toasts(UserType $type, TaskStatus $from, TaskStatus $to): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['status' => $from, 'title' => 'Stuck card']);

        $this->board($this->userOfType($type, $project), $project)
            ->call('moveTaskOnBoard', $task->id, 0, $to->value)
            ->assertHasNoErrors()
            ->assertDispatched('toast-show')
            ->assertSeeHtmlInOrder(['data-test="board-cards-'.$from->value.'"', 'Stuck card']);

        $this->assertSame($from, $task->refresh()->status);
    }

    public function test_a_forged_move_of_a_task_hidden_from_the_viewer_gets_404(): void
    {
        $project = Project::factory()->create();
        $hidden = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();

        $this->board($this->userOfType(UserType::Subcontractor, $project), $project)
            ->call('moveTaskOnBoard', $hidden->id, 0, TaskStatus::InProgress->value)
            ->assertNotFound();

        $this->assertSame(TaskStatus::NotStarted, $hidden->refresh()->status);
    }

    public function test_a_move_to_an_unknown_status_is_rejected(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $this->board(User::factory()->admin()->create(), $project)
            ->call('moveTaskOnBoard', $task->id, 0, 'archived')
            ->assertHasErrors('status');

        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
    }

    public function test_the_view_is_read_from_the_query_string_and_falls_back_to_the_list(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $admin = User::factory()->admin()->create();

        $this->board($admin, $project)
            ->assertSet('view', 'board')
            ->assertSeeHtml('data-test="task-board"')
            ->set('view', 'gallery')
            ->assertSet('view', 'list')
            ->assertSeeHtml('data-test="task-lists"')
            ->assertDontSeeHtml('data-test="task-board"');

        Livewire::withQueryParams(['view' => 'gallery'])
            ->actingAs($admin)
            ->test('pages::projects.show', ['project' => $project])
            ->assertSet('view', 'list')
            ->assertSeeHtml('data-test="task-lists"');

        $this->actingAs($admin)
            ->get(route('projects.tasks.show', [$project, $task, 'view' => 'board']))
            ->assertOk()
            ->assertSee(['data-test="task-board"', 'data-test="task-detail"'], false);
    }

    public function test_a_task_url_shows_the_board_with_the_filters_from_its_query_string_behind_the_flyout(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $task = Task::factory()->for($list)->create(['title' => 'Order scaffolding']);
        Task::factory()->for($list)->inProgress()->create(['title' => 'Paint the hallway']);

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.tasks.show', [$project, $task, 'view' => 'board', 'search' => 'scaffold']));

        $response->assertOk()
            ->assertSee(['data-test="task-board"', 'data-test="board-count-in_progress">0<', 'data-test="task-detail"'], false)
            ->assertDontSee('data-test="task-lists"', false);
    }

    public function test_task_updated_event_re_renders_the_board(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Old title']);
        $board = $this->board(User::factory()->admin()->create(), $project)->assertSee('Old title');

        $task->update(['title' => 'New title', 'status' => TaskStatus::QualityAssurance]);

        $board->dispatch('task-updated', taskId: $task->id)
            ->assertSet('view', 'board')
            ->assertSeeHtmlInOrder(['data-test="board-cards-qa"', 'New title'])
            ->assertDontSee('Old title');
    }

    public function test_overdue_open_cards_are_marked_but_completed_ones_are_not(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create(['due_on' => now()->subDays(2)]);
        Task::factory()->for($list)->completed()->create(['due_on' => now()->subDays(2)]);
        Task::factory()->for($list)->create(['due_on' => now()->addDay()]);

        $html = $this->board(User::factory()->admin()->create(), $project)->html();

        $this->assertSame(1, substr_count($html, 'data-overdue'));
        $this->assertSame(3, substr_count($html, 'data-test="due-on"'));
    }

    public function test_the_board_runs_the_same_number_of_queries_however_many_cards_it_shows(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $this->addDetailedTasks($list, $sub, 1);

        $fewCardsQueries = $this->countBoardQueries($sub, $project);

        $this->addDetailedTasks($list, $sub, 4);

        $this->assertSame($fewCardsQueries, $this->countBoardQueries($sub, $project));
    }

    /**
     * Add the given number of tasks per status, each with an assignee, a tag, a comment and a file.
     */
    private function addDetailedTasks(TaskList $list, User $assignee, int $perStatus): void
    {
        foreach (TaskStatus::cases() as $status) {
            Task::factory()->for($list)->count($perStatus)->create(['status' => $status])->each(function (Task $task) use ($assignee): void {
                $task->assignees()->attach($assignee);
                $task->tags()->attach(Tag::factory()->create());
                Comment::factory()->for($task)->subcontractorSide()->create();
                Attachment::factory()->for($task)->forAudience(AttachmentAudience::Subcontractor)->create();
            });
        }
    }

    private function countBoardQueries(User $viewer, Project $project): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($viewer)->get(route('projects.show', [$project, 'view' => 'board']))->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
