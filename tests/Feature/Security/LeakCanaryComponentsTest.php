<?php

namespace Tests\Feature\Security;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\TaskStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: every Livewire component a client or subcontractor can reach keeps the other side's canaries out of
 * its HTML, its serialized snapshot and its effects, including after the viewer tampers with public properties or
 * calls actions on records of the other side.
 */
class LeakCanaryComponentsTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_the_project_page_component_holds_no_canaries_under_any_filter(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $otherSideTag = $viewer->isClient() ? $fixture->subcontractorTag : $fixture->clientTag;
        $page = Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project]);

        $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: project page");

        foreach ([
            'every task' => ['incompleteOnly', false],
            'completed tasks' => ['status', TaskStatus::Completed->value],
            'unassigned tasks' => ['assignee', 'unassigned'],
            'tasks assigned to the viewer' => ['assignee', 'me'],
            'a search for the canary token' => ['search', 'SECRET'],
            'the other side\'s tag' => ['tag', (string) $otherSideTag->id],
        ] as $filter => [$property, $value]) {
            $page->set($property, $value);

            $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: project page filtered by {$filter}");

            $page->call('clearFilters');
        }
    }

    #[DataProvider('viewers')]
    public function test_the_projects_index_component_holds_no_canaries_when_searched_or_archived(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        $index = Livewire::actingAs($viewer)->test('pages::projects.index');

        $this->assertComponentHasNoCanaries($index, $canaries, "{$role}: projects index");
        $this->assertComponentHasNoCanaries($index->set('search', 'SECRET'), $canaries, "{$role}: projects index searched for the canary token");
        $this->assertComponentHasNoCanaries($index->set('search', '')->set('archived', true), $canaries, "{$role}: archived projects");
    }

    #[DataProvider('viewers')]
    public function test_the_project_page_component_refuses_the_hidden_list_with_404(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $page = Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project])
            ->call('toggleCompletedTasks', $fixture->hiddenList($viewer)->id);

        $page->assertNotFound();
    }

    #[DataProvider('viewers')]
    public function test_the_new_task_modal_holds_no_canaries_when_open_or_fed_the_other_sides_ids(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $otherSideTag = $viewer->isClient() ? $fixture->subcontractorTag : $fixture->clientTag;
        $otherSidePerson = $viewer->isClient() ? $fixture->subcontractor : $fixture->client;

        $modal = Livewire::actingAs($viewer)
            ->test('projects.new-task', ['project' => $fixture->project])
            ->call('start', $fixture->sharedList->id);

        $this->assertComponentHasNoCanaries($modal, $canaries, "{$role}: open New task modal");

        $modal->set('title', 'Forged')
            ->set('assigneeIds', [(string) $otherSidePerson->id])
            ->set('tagIds', [(string) $otherSideTag->id])
            ->call('save')
            ->assertHasErrors(['assignees']);

        $this->assertComponentHasNoCanaries($modal, $canaries, "{$role}: New task modal fed the other side's ids");
        $this->assertDatabaseMissing('tasks', ['title' => 'Forged']);
        $modal->call('start', $fixture->hiddenList($viewer)->id)->assertNotFound();
    }

    #[DataProvider('viewers')]
    public function test_the_project_page_component_routed_to_each_list_and_task_holds_no_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach ($fixture->visibleLists($viewer) as $list) {
            $page = Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project, 'taskList' => $list])
                ->set('incompleteOnly', false);

            $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: list page {$list->name}");
        }

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $page = Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project, 'task' => $task]);

            $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: task page {$task->title}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_task_panel_opens_each_visible_task_without_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $panel = Livewire::actingAs($viewer)->test('tasks.panel', ['project' => $fixture->project]);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $panel->call('open', $task->id);

            $panel->assertSet('taskId', $task->id);
            $this->assertComponentHasNoCanaries($panel, $fixture->canariesHiddenFrom($viewer), "{$role}: task panel opened on {$task->title}");
        }

        $panel->call('open', $fixture->sharedTask->id)->assertSee($fixture->ownDescriptionCanary($viewer));
    }

    #[DataProvider('viewers')]
    public function test_the_task_panel_refuses_hidden_and_foreign_tasks_with_404(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ([...$fixture->hiddenTasks($viewer), 'foreign task' => $fixture->foreignTask] as $label => $task) {
            $panel = Livewire::actingAs($viewer)->test('tasks.panel', ['project' => $fixture->project])->call('open', $task->id);

            $panel->assertNotFound();
            $this->assertNoCanaries((string) json_encode($panel->effects), $fixture->canariesHiddenFrom($viewer), "{$role}: task panel asked for the {$label}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_task_detail_holds_no_canaries_and_refuses_the_other_sides_description(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSide = $fixture->sideOf($viewer)->opposite();

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $detail = Livewire::actingAs($viewer)->test('tasks.detail', ['task' => $task]);

            $this->assertComponentHasNoCanaries($detail, $fixture->canariesHiddenFrom($viewer), "{$role}: task detail {$task->title}");

            $detail->call('editDescription', $otherSide->value);

            $detail->assertNotFound();
        }
    }

    #[DataProvider('viewers')]
    public function test_the_comment_thread_holds_no_canaries_in_any_mode(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $thread = Livewire::actingAs($viewer)->test('comments.thread', ['task' => $task]);

            $this->assertComponentHasNoCanaries($thread, $canaries, "{$role}: comment thread on {$task->title}");

            foreach ([...array_map(fn (Side $side): string => $side->value, Side::cases()), 'all'] as $mode) {
                $thread->set('mode', $mode)->set('composerSide', $mode);

                $this->assertComponentHasNoCanaries($thread, $canaries, "{$role}: comment thread on {$task->title} switched to {$mode}");
            }
        }
    }

    #[DataProvider('viewers')]
    public function test_the_comment_thread_shows_the_viewers_own_side_of_the_shared_task(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $thread = Livewire::actingAs($viewer)->test('comments.thread', ['task' => $fixture->sharedTask]);

        $thread->assertSee($fixture->ownCommentCanary($viewer))->assertSet('mode', '');
    }

    #[DataProvider('viewers')]
    public function test_the_comment_thread_refuses_actions_on_the_other_sides_comments_with_404(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSideComment = $fixture->otherSideComment($viewer);

        foreach (['showComment', 'edit', 'confirmDelete', 'startTransfer'] as $action) {
            $thread = Livewire::actingAs($viewer)->test('comments.thread', ['task' => $fixture->sharedTask])
                ->call($action, $otherSideComment->id);

            $thread->assertNotFound();
            $this->assertNoCanaries((string) json_encode($thread->effects), $fixture->canariesHiddenFrom($viewer), "{$role}: comment thread {$action} on the other side");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_comment_thread_refuses_to_notify_the_other_side_and_keeps_its_own_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSidePerson = $viewer->isClient() ? $fixture->subcontractor : $fixture->client;

        $thread = Livewire::actingAs($viewer)->test('comments.thread', ['task' => $fixture->sharedTask])
            ->set('mode', 'all')
            ->set('composerSide', $fixture->sideOf($viewer)->opposite()->value)
            ->set('body', '<p>Hello</p>')
            ->set('notify', [(string) $otherSidePerson->id])
            ->call('post');

        $thread->assertHasErrors('notify');
        $this->assertDatabaseMissing('comments', ['body' => '<p>Hello</p>']);
    }

    #[DataProvider('viewers')]
    public function test_the_task_files_hold_no_canaries_for_any_chosen_audience(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $files = Livewire::actingAs($viewer)->test('attachments.task-files', ['task' => $task]);

            $this->assertComponentHasNoCanaries($files, $canaries, "{$role}: task files on {$task->title}");

            foreach (AttachmentAudience::cases() as $audience) {
                $files->set('audience', $audience->value);

                $this->assertComponentHasNoCanaries($files, $canaries, "{$role}: task files on {$task->title} with audience {$audience->value}");
            }
        }
    }

    #[DataProvider('viewers')]
    public function test_the_task_files_refuse_to_delete_the_other_sides_file_with_404(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSideFile = $fixture->attachments[$viewer->isClient() ? 'SUBSECRET-TASK-FILE.pdf' : 'CLIENTSECRET-TASK-FILE.pdf'];

        $files = Livewire::actingAs($viewer)->test('attachments.task-files', ['task' => $fixture->sharedTask])
            ->call('confirmDelete', $otherSideFile->id);

        $files->assertNotFound();
        $this->assertModelExists($otherSideFile);
    }

    #[DataProvider('viewers')]
    public function test_the_breadcrumbs_list_only_visible_siblings(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $breadcrumbs = Livewire::actingAs($viewer)->test('navigation.breadcrumbs', ['project' => $fixture->project, 'task' => $task]);

            $this->assertComponentHasNoCanaries($breadcrumbs, $canaries, "{$role}: breadcrumbs on {$task->title}");
        }

        foreach ([...$fixture->hiddenTasks($viewer), 'foreign task' => $fixture->foreignTask] as $label => $task) {
            $breadcrumbs = Livewire::actingAs($viewer)->test('navigation.breadcrumbs', ['project' => $fixture->project])
                ->dispatch('task-panel-opened', taskId: $task->id);

            $this->assertComponentHasNoCanaries($breadcrumbs, $canaries, "{$role}: breadcrumbs told to show the {$label}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_notification_bell_lists_only_visible_comments_on_the_viewers_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $bell = Livewire::actingAs($viewer)->test('notifications.bell');

        $this->assertComponentHasNoCanaries($bell, $fixture->canariesHiddenFrom($viewer), "{$role}: notification bell");
        $bell->assertSeeHtml('aria-label="Notifications, 1 unread"')->assertSee('Homepage hero');
    }

    #[DataProvider('viewers')]
    public function test_the_notification_bell_refuses_to_open_a_notification_for_the_other_side_with_404(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $notificationId = DB::table('comment_recipients')
            ->where('user_id', $viewer->id)
            ->where('comment_id', $fixture->otherSideComment($viewer)->id)
            ->value('id');

        $bell = Livewire::actingAs($viewer)->test('notifications.bell')->call('open', $notificationId);

        $bell->assertNotFound();
        $this->assertDatabaseHas('comment_recipients', ['id' => $notificationId, 'read_at' => null]);
    }

    #[DataProvider('viewers')]
    public function test_the_task_timer_holds_no_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $timer = Livewire::actingAs($viewer)->test('time.task-timer', ['task' => $task]);

            $this->assertComponentHasNoCanaries($timer, $fixture->canariesHiddenFrom($viewer), "{$role}: task timer on {$task->title}");
        }
    }

    public function test_the_task_timer_shows_the_subcontractor_only_their_own_time(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $timer = Livewire::actingAs($fixture->subcontractor)->test('time.task-timer', ['task' => $fixture->sharedTask]);

        $timer->assertSeeHtml('data-test="own-time-total">13:47</dd>')
            ->assertSee('SUBSECRET-ENTRY: slider build')
            ->assertDontSeeHtml('data-test="task-time-total"');
    }

    public function test_the_task_timer_refuses_another_subcontractors_entry_with_404(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $timer = Livewire::actingAs($fixture->subcontractor)->test('time.task-timer', ['task' => $fixture->sharedTask])
            ->call('editEntry', $fixture->otherSubcontractorEntry->id);

        $timer->assertNotFound();
    }

    public function test_my_time_holds_no_canaries_when_searching_choosing_or_editing(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $canaries = $fixture->canariesHiddenFrom($fixture->subcontractor);
        $ownEntryOnHiddenTask = $fixture->subcontractor->timeEntries()->where('task_id', $fixture->taskHiddenFromSubcontractors->id)->sole();

        $time = Livewire::actingAs($fixture->subcontractor)->test('pages::time.index');

        $this->assertComponentHasNoCanaries($time, $canaries, 'subcontractor: my time');
        $this->assertComponentHasNoCanaries($time->call('openLog')->set('taskSearch', 'SECRET'), $canaries, 'subcontractor: my time task search for the canary token');
        $this->assertComponentHasNoCanaries($time->set('taskSearch', '')->set('logTaskId', (string) $fixture->taskHiddenFromSubcontractors->id), $canaries, 'subcontractor: my time with a hidden task chosen');
        $this->assertComponentHasNoCanaries($time->call('editEntry', $ownEntryOnHiddenTask->id), $canaries, 'subcontractor: my time editing an entry on a hidden task');
        $time->assertSee('Task no longer available');
    }

    public function test_my_time_refuses_another_subcontractors_entry_with_404(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $time = Livewire::actingAs($fixture->subcontractor)->test('pages::time.index')
            ->call('editEntry', $fixture->otherSubcontractorEntry->id);

        $time->assertNotFound();
    }

    #[DataProvider('viewers')]
    public function test_the_timer_indicator_holds_no_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $indicator = Livewire::actingAs($viewer)->test('time.indicator');

        $this->assertComponentHasNoCanaries($indicator, $fixture->canariesHiddenFrom($viewer), "{$role}: timer indicator");
    }

    public function test_the_timer_indicator_hides_the_title_of_a_task_hidden_since_the_timer_started(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $indicator = Livewire::actingAs($fixture->subcontractor)->test('time.indicator');

        $indicator->assertSeeHtml('data-running')->assertSee('Timer running');
    }
}
