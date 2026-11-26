<?php

namespace Tests\Feature\Dashboard;

use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\UserType;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Database\Factories\TaskFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DashboardPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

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

    public function test_up_next_lists_the_viewers_open_assigned_tasks_soonest_due_first_and_undated_last(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $undated = $this->assignedTo($viewer, $project)->create();
        $later = $this->assignedTo($viewer, $project)->create(['due_on' => '2026-12-10']);
        $tomorrowLow = $this->assignedTo($viewer, $project)->priority(TaskPriority::Low)->create(['due_on' => '2026-11-27']);
        $tomorrowHigh = $this->assignedTo($viewer, $project)->priority(TaskPriority::High)->create(['due_on' => '2026-11-27']);
        $overdue = $this->assignedTo($viewer, $project)->inQualityAssurance()->create(['due_on' => '2026-11-20']);
        $this->assignedTo($viewer, $project)->completed()->create(['due_on' => '2026-11-01']);
        $this->taskIn($project)->create(['due_on' => '2026-11-01']);
        $this->assignedTo($viewer, Project::factory()->archived()->hasAttached($viewer, [], 'members')->create())->create(['due_on' => '2026-11-01']);

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $this->assertSame(
            [$overdue->id, $tomorrowHigh->id, $tomorrowLow->id, $later->id, $undated->id],
            $component->instance()->upNext->modelKeys(),
        );
    }

    public function test_up_next_shows_at_most_eight_tasks(): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $this->assignedTo($viewer, $project)->count(9)->create();

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $this->assertCount(8, $component->instance()->upNext);
    }

    #[DataProvider('nonAdminTypes')]
    public function test_up_next_and_the_stat_tiles_leave_out_tasks_the_viewer_may_not_see(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $hiddenFlag = (string) $type->hiddenFlagColumn();
        $hiddenList = TaskList::factory()->for($project)->create([$hiddenFlag => true]);
        $this->assignedTo($viewer, $project)->create(['title' => 'Visible task']);
        $this->assignedTo($viewer, $project)->create(['title' => 'HIDDEN-TASK', $hiddenFlag => true]);
        Task::factory()->for($hiddenList)->hasAttached($viewer, [], 'assignees')->create(['title' => 'TASK-IN-HIDDEN-LIST']);
        $this->assignedTo($viewer, Project::factory()->create())->create(['title' => 'OTHER-PROJECT-TASK']);
        $this->assignedTo($viewer, $project)->create(['title' => 'TRASHED-TASK'])->delete();

        $response = $this->actingAs($viewer)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Visible task')
            ->assertDontSee(['HIDDEN-TASK', 'TASK-IN-HIDDEN-LIST', 'OTHER-PROJECT-TASK', 'TRASHED-TASK']);
        $this->assertSame(1, Livewire::actingAs($viewer)->test('pages::dashboard')->instance()->stats['open']);
    }

    public function test_stat_tiles_count_open_overdue_and_due_this_week_tasks_on_the_viewers_calendar(): void
    {
        $this->travelTo('2026-11-25 04:30:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $viewer->forceFill(['timezone' => 'America/Chicago'])->save();
        $this->assignedTo($viewer, $project)->create(['due_on' => '2026-11-23']);
        $this->assignedTo($viewer, $project)->create(['due_on' => '2026-11-24']);
        $this->assignedTo($viewer, $project)->inProgress()->create(['due_on' => '2026-11-29']);
        $this->assignedTo($viewer, $project)->create(['due_on' => '2026-11-30']);
        $this->assignedTo($viewer, $project)->create();
        $this->assignedTo($viewer, $project)->completed()->create(['due_on' => '2026-11-23']);

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $this->assertSame(['open' => 5, 'overdue' => 1, 'due_this_week' => 2], $component->instance()->stats);
        $component->assertSeeInOrder(['My open tasks', '5', 'Overdue', '1', 'Due this week', '2']);
    }

    public function test_for_you_lists_the_latest_notifications_for_comments_still_visible_to_the_viewer(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = $this->taskIn($project)->create(['title' => 'Visible task']);
        $older = $this->notifiedComment($client, $task, ['body_text' => 'Older comment']);
        $this->travel(1)->minute();
        $newer = $this->notifiedComment($client, $task, ['body_text' => 'Newer comment']);
        $this->notifiedComment($client, $this->taskIn($project)->hiddenFromClients()->create(), ['body_text' => 'HIDDEN-TASK-COMMENT']);
        $this->notifiedComment($client, $task, ['body_text' => 'DELETED-COMMENT'])->delete();
        $this->notifiedComment($client, $task, ['body_text' => 'OTHER-SIDE-COMMENT', 'side' => Side::Subcontractor]);
        $this->notifiedComment(User::factory()->admin()->create(), $task, ['body_text' => 'SOMEONE-ELSES-COMMENT']);

        $component = Livewire::actingAs($client)->test('pages::dashboard');

        $this->assertSame([$newer->id, $older->id], $component->instance()->notifications->modelKeys());
        $component->assertSeeInOrder(['For you', 'Visible task', 'Newer comment', 'Visible task', 'Older comment'])
            ->assertDontSee(['HIDDEN-TASK-COMMENT', 'DELETED-COMMENT', 'OTHER-SIDE-COMMENT', 'SOMEONE-ELSES-COMMENT'])
            ->assertSee(route('projects.tasks.show', [$project, $task]));
    }

    public function test_for_you_shows_at_most_eight_notifications(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = $this->taskIn($project)->create();

        foreach (range(1, 9) as $number) {
            $this->notifiedComment($client, $task);
        }

        $component = Livewire::actingAs($client)->test('pages::dashboard');

        $this->assertCount(8, $component->instance()->notifications);
    }

    public function test_for_you_masks_authors_the_viewer_may_not_see(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $clientAuthor = User::factory()->client($project->company)->create(['name' => 'Casey Clientname']);
        $this->notifiedComment($subcontractor, $this->taskIn($project)->create(['title' => 'Sub task']), [
            'side' => Side::Subcontractor,
            'author_id' => $clientAuthor->id,
        ]);

        Livewire::actingAs($subcontractor)->test('pages::dashboard')
            ->assertSee('Sub task')
            ->assertSee('data-masked', false)
            ->assertDontSee('Casey Clientname');
    }

    /**
     * @return array<string, array{UserType, Side, bool}>
     */
    public static function notificationSides(): array
    {
        return [
            'admin' => [UserType::Admin, Side::Subcontractor, true],
            'client' => [UserType::Client, Side::Client, false],
            'subcontractor' => [UserType::Subcontractor, Side::Subcontractor, false],
        ];
    }

    #[DataProvider('notificationSides')]
    public function test_only_admins_see_which_side_a_notification_is_on(UserType $type, Side $side, bool $seesSide): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $this->notifiedComment($viewer, $this->taskIn($project)->create(), ['side' => $side, 'body_text' => 'Visible comment']);

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $component->assertSee('Visible comment');
        $seesSide
            ? $component->assertSee('data-side="'.$side->value.'"', false)
            : $component->assertDontSee('data-side=', false);
    }

    public function test_starred_projects_lists_the_viewers_starred_active_projects_with_their_visible_open_tasks(): void
    {
        $viewer = User::factory()->client()->create();
        $starred = Project::factory()->for($viewer->company)->create(['name' => 'Website relaunch']);
        $unstarred = Project::factory()->for($viewer->company)->create(['name' => 'Intranet']);
        $archived = Project::factory()->for($viewer->company)->archived()->create(['name' => 'Old brochure']);
        $starred->members()->attach($viewer, ['starred_at' => now()]);
        $unstarred->members()->attach($viewer);
        $unstarred->members()->attach(User::factory()->client($viewer->company)->create(), ['starred_at' => now()]);
        $archived->members()->attach($viewer, ['starred_at' => now()]);
        $this->taskIn($starred)->count(2)->create();
        $this->taskIn($starred)->completed()->create();
        $this->taskIn($starred)->hiddenFromClients()->create();

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $this->assertSame([$starred->id], $component->instance()->starredProjects->modelKeys());
        $component->assertSee('Website relaunch')
            ->assertSee('2 open tasks')
            ->assertSee(route('projects.show', $starred))
            ->assertDontSee(['Intranet', 'Old brochure']);
    }

    public function test_starred_projects_shows_the_six_most_recently_starred(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $viewer = User::factory()->admin()->create();
        $projects = Project::factory()->count(7)->create();

        foreach ($projects as $project) {
            $this->travel(1)->minute();
            $project->members()->attach($viewer, ['starred_at' => now()]);
        }

        $component = Livewire::actingAs($viewer)->test('pages::dashboard');

        $this->assertSame(array_values($projects->reverse()->take(6)->modelKeys()), $component->instance()->starredProjects->modelKeys());
    }

    private function assignedTo(User $assignee, Project $project): TaskFactory
    {
        return $this->taskIn($project)->hasAttached($assignee, [], 'assignees');
    }

    private function taskIn(Project $project): TaskFactory
    {
        return Task::factory()->for(TaskList::factory()->for($project));
    }

    /**
     * A comment on the task (client side unless overridden) with the user among its recipients.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function notifiedComment(User $recipient, Task $task, array $attributes = []): Comment
    {
        $comment = Comment::factory()->for($task)->clientSide()->create($attributes);
        $comment->recipients()->attach($recipient);

        return $comment;
    }
}
