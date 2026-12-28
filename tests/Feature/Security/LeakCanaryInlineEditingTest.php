<?php

namespace Tests\Feature\Security;

use App\Actions\Tasks\TaskRowActions;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: inline editing in the project's task list, used as a client and as a subcontractor, never carries the
 * other side's canaries: not in the rows' actions, the quick-actions toolbar, the inline editor's HTML, snapshot or
 * effects, whatever it is opened on, nor in the responses to refused or hidden edits.
 */
class LeakCanaryInlineEditingTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_list_pages_with_row_actions_render_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = ['project list' => route('projects.show', [$fixture->project, 'incomplete' => 0])];

        foreach ($fixture->visibleLists($viewer) as $list) {
            $urls["list {$list->name}"] = route('projects.task-lists.show', [$fixture->project, $list, 'incomplete' => 0]);
        }

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertOk()
                ->assertSee('data-test="row-toolbar"', false)
                ->assertSee('data-test="inline-editor"', false);
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_every_row_the_viewer_may_see_gets_its_actions_and_the_list_holds_no_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $page = Livewire::actingAs($viewer)
            ->test('pages::projects.show', ['project' => $fixture->project])
            ->set('incompleteOnly', false);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $page->assertSeeHtml('data-task-row="'.$task->id.'"');
        }

        $this->assertSame(count($fixture->visibleTasks($viewer)), substr_count($page->html(), 'data-row-actions="'));
        $this->assertComponentHasNoCanaries($page, $fixture->canariesHiddenFrom($viewer), "{$role}: list with row actions");
    }

    /**
     * Clients may change the due date, assignees, priority and tags of every task they see; subcontractors the
     * assignees and tags of every task they see, and the status of unfinished ones. The rest is refused.
     */
    #[DataProvider('viewers')]
    public function test_the_inline_editor_opens_only_what_the_viewer_may_change_and_holds_no_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $openableFields = $viewer->isClient() ? ['due_on', 'assignees', 'priority', 'tags'] : ['assignees', 'tags'];
        $statusOpenable = $viewer->isSubcontractor() ? [$fixture->sharedTask->id, $fixture->taskInListHiddenFromClients->id] : [];

        $this->assertComponentHasNoCanaries($this->editor($viewer, $fixture), $canaries, "{$role}: inline editor before it is opened");

        foreach ($fixture->visibleTasks($viewer) as $task) {
            foreach (TaskRowActions::FIELDS as $field) {
                $surface = "{$role}: inline editor opened on the {$field} of {$task->title}";
                $editor = $this->editor($viewer, $fixture)->call('open', $task->id, $field);

                if ($field === 'status' && in_array($task->id, $statusOpenable, true)) {
                    $editor->assertOk()->assertSet('taskId', $task->id)->assertDontSee('Completed');
                    $this->assertComponentHasNoCanaries($editor, $canaries, $surface);
                } elseif (in_array($field, $openableFields, true)) {
                    $editor->assertOk()->assertSet('taskId', $task->id);
                    $this->assertComponentHasNoCanaries($editor, $canaries, $surface);
                } else {
                    $editor->assertForbidden();
                    $this->assertNoCanaries((string) json_encode($editor->effects), $canaries, "{$surface} (refused)");
                }
            }
        }
    }

    #[DataProvider('viewers')]
    public function test_inline_changes_leak_no_canaries_whether_allowed_or_refused(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $task = $fixture->sharedTask;
        $otherSide = $viewer->isClient() ? [$fixture->subcontractor->id, $fixture->otherSubcontractor->id] : [$fixture->client->id];

        $editor = $this->editor($viewer, $fixture)->call('removeTag', $task->id, $fixture->sharedTag->id);
        $this->assertNoCanaries((string) json_encode($editor->effects), $canaries, "{$role}: tag removal");
        $this->assertFalse($task->tags()->whereKey($fixture->sharedTag->id)->exists());

        $editor = $this->editor($viewer, $fixture)->call('open', $task->id, 'assignees')->call('clearAssignees');
        $this->assertComponentHasNoCanaries($editor, $canaries, "{$role}: cleared assignees");
        $this->assertEqualsCanonicalizing($otherSide, $task->assignees()->pluck('users.id')->all(), "{$role}: the other side stays assigned");

        $editor = $this->editor($viewer, $fixture)->call('open', $task->id, 'tags');
        $editor = $viewer->isClient()
            ? $editor->call('setStatus', TaskStatus::InProgress->value)
            : $editor->call('setPriority', TaskPriority::High->value);
        $editor->assertDispatched('toast-show');
        $this->assertNoCanaries((string) json_encode($editor->effects), $canaries, "{$role}: refused change");

        if ($viewer->isSubcontractor()) {
            foreach ([TaskStatus::InProgress, TaskStatus::Completed, TaskStatus::NotStarted] as $status) {
                $editor = $this->editor($viewer, $fixture)->call('open', $task->id, 'status')->call('setStatus', $status->value);

                $this->assertComponentHasNoCanaries($editor, $canaries, "{$role}: inline status change to {$status->label()}");
            }
        }
    }

    #[DataProvider('viewers')]
    public function test_inline_edits_of_hidden_and_foreign_tasks_get_404_and_change_nothing(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach ([...$fixture->hiddenTasks($viewer), 'foreign task' => $fixture->foreignTask] as $label => $task) {
            $tagIds = $task->tags()->pluck('tags.id')->all();
            $statusBefore = $task->status;

            foreach ([
                'open the status' => fn (Testable $editor) => $editor->call('open', $task->id, 'status'),
                'open the tags' => fn (Testable $editor) => $editor->call('open', $task->id, 'tags'),
                'remove a tag' => fn (Testable $editor) => $editor->call('removeTag', $task->id, $tagIds[0] ?? $fixture->sharedTag->id),
            ] as $attempt => $forge) {
                $editor = $forge($this->editor($viewer, $fixture));

                $editor->assertNotFound();
                $this->assertNoCanaries((string) json_encode($editor->effects), $canaries, "{$role}: {$attempt} of the {$label}");
            }

            $this->assertSame($statusBefore, $task->refresh()->status, "{$role}: the {$label} kept its status");
            $this->assertSame($tagIds, $task->tags()->pluck('tags.id')->all(), "{$role}: the {$label} kept its tags");
        }
    }

    private function editor(User $viewer, LeakCanaryProject $fixture): Testable
    {
        return Livewire::actingAs($viewer)->test('projects.inline-editor', ['project' => $fixture->project]);
    }
}
