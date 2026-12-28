<?php

namespace Tests\Feature\Projects;

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Comments\PostComment;
use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\DeleteTask;
use App\Actions\Tasks\UpdateTask;
use App\Actions\Time\LogTime;
use App\Actions\Time\UserTime;
use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectActivityPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private Project $project;

    private User $admin;

    private User $client;

    private User $subcontractor;

    private Task $task;

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function singleSideViewers(): array
    {
        return [
            'client' => ['client', ['CLIENT-SIDE-NOTE', 'CLIENT-FILE.txt', 'CLIENT-PERSON'], ['SUB-SIDE-NOTE', 'SUB-FILE.txt', 'SUB-PERSON']],
            'subcontractor' => ['subcontractor', ['SUB-SIDE-NOTE', 'SUB-FILE.txt', 'SUB-PERSON'], ['CLIENT-SIDE-NOTE', 'CLIENT-FILE.txt', 'CLIENT-PERSON']],
        ];
    }

    /**
     * @param  list<string>  $own
     * @param  list<string>  $other
     */
    #[DataProvider('singleSideViewers')]
    public function test_a_member_sees_shared_activity_and_their_own_side_only(string $role, array $own, array $other): void
    {
        $this->seedActivity();
        $viewer = $role === 'client' ? $this->client : $this->subcontractor;

        $response = $this->actingAs($viewer)->get(route('projects.activity', $this->project));

        $response->assertOk()
            ->assertSee([...$own, 'Homepage redesign', 'changed the status', 'changed the priority'])
            ->assertDontSee($other)
            ->assertSeeHtml('data-masked')
            ->assertDontSeeHtml('data-audience=')
            ->assertDontSeeHtml('data-activity-type="task_visibility_changed"');

        $page = Livewire::actingAs($viewer)->test('pages::projects.activity', ['project' => $this->project]);

        foreach ($other as $canary) {
            $this->assertStringNotContainsString($canary, (string) json_encode($page->snapshot));
        }
    }

    public function test_clients_never_see_logged_time_and_subcontractors_only_their_own(): void
    {
        $this->seedActivity();

        $this->actingAs($this->client)->get(route('projects.activity', $this->project))
            ->assertOk()
            ->assertDontSeeHtml('data-activity-type="time_logged"')
            ->assertDontSeeHtml('value="time"');

        $subPage = $this->actingAs($this->subcontractor)->get(route('projects.activity', $this->project))->assertOk();
        $this->assertSame(1, substr_count((string) $subPage->getContent(), 'data-activity-type="time_logged"'));
        $subPage->assertSeeHtml('data-test="activity-minutes">1h 30m<')->assertSeeHtml('value="time"');

        $adminPage = $this->actingAs($this->admin)->get(route('projects.activity', $this->project))->assertOk();
        $this->assertSame(2, substr_count((string) $adminPage->getContent(), 'data-activity-type="time_logged"'));
        $adminPage->assertSeeHtml('data-test="activity-minutes">45m<');
    }

    public function test_an_admin_sees_every_side_with_audience_badges_and_keeps_a_deleted_tasks_history(): void
    {
        $this->seedActivity();

        $this->actingAs($this->admin)->get(route('projects.activity', $this->project))
            ->assertOk()
            ->assertSee(['CLIENT-SIDE-NOTE', 'SUB-SIDE-NOTE', 'CLIENT-FILE.txt', 'SUB-FILE.txt', 'CLIENT-PERSON', 'SUB-PERSON', 'hid it from clients'])
            ->assertSeeHtml(['data-audience="client"', 'data-audience="subcontractor"', 'data-audience="admins"', 'data-task-link="'.$this->task->id.'"']);

        app(DeleteTask::class)->handle($this->admin, $this->task);

        $this->actingAs($this->admin)->get(route('projects.activity', $this->project))
            ->assertOk()
            ->assertSee(['Homepage redesign', 'deleted the task', 'Deleted', 'changed the status'])
            ->assertDontSee('CLIENT-SIDE-NOTE')
            ->assertDontSeeHtml('data-task-link="'.$this->task->id.'"');

        $this->actingAs($this->client)->get(route('projects.activity', $this->project))
            ->assertOk()
            ->assertDontSee(['Homepage redesign', 'CLIENT-SIDE-NOTE'])
            ->assertSee('No activity yet.');
    }

    public function test_the_category_filter_narrows_the_feed(): void
    {
        $this->seedActivity();

        $page = Livewire::actingAs($this->client)->test('pages::projects.activity', ['project' => $this->project])
            ->set('category', 'comments')
            ->assertSeeHtml('data-activity-type="comment_posted"')
            ->assertDontSeeHtml('data-activity-type="task_created"');

        $page->set('category', 'time')
            ->assertSeeHtml('data-activity-type="task_created"')
            ->assertDontSeeHtml('data-activity-type="time_logged"');
    }

    public function test_load_more_shows_older_activity(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        Activity::factory()->forTask($task)->count(31)->create();

        $page = Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.activity', ['project' => $project]);

        $this->assertSame(30, substr_count($page->html(), 'data-test="activity"'));
        $page->assertSeeHtml('data-test="activity-load-more"');

        $page->call('loadMore');

        $this->assertSame(31, substr_count($page->html(), 'data-test="activity"'));
        $page->assertDontSeeHtml('data-test="activity-load-more"');
    }

    public function test_activity_is_newest_first_by_when_it_happened_and_grouped_in_the_viewers_timezone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 15:00:00', 'UTC'));
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $viewer = User::factory()->admin()->create(['timezone' => 'America/Chicago']);

        foreach (['2026-12-09 03:00:00', '2026-12-09 14:00:00', '2026-11-30 18:00:00'] as $at) {
            Activity::factory()->forTask($task)->create(['created_at' => CarbonImmutable::parse($at, 'UTC')]);
        }

        Livewire::actingAs($viewer)->test('pages::projects.activity', ['project' => $project])
            ->assertSeeInOrder(['Today', 'Yesterday', 'Monday, November 30']);
    }

    public function test_people_outside_the_project_get_not_found(): void
    {
        $this->seedActivity();

        foreach ([UserType::Client, UserType::Subcontractor] as $type) {
            $outsider = $type === UserType::Client
                ? User::factory()->client($this->project->company)->create()
                : User::factory()->subcontractor()->create();

            $this->actingAs($outsider)->get(route('projects.activity', $this->project))->assertNotFound();
        }
    }

    public function test_the_project_header_links_to_the_page_and_the_breadcrumb_names_it(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);

        $this->actingAs($client)->get(route('projects.show', $project))
            ->assertOk()
            ->assertSeeHtml('data-test="project-activity-link"');

        $this->actingAs($client)->get(route('projects.activity', $project))
            ->assertOk()
            ->assertSeeHtml('data-segment="section"')
            ->assertSee('No activity yet.');
    }

    /**
     * A project with a client, a subcontractor and an admin, and one task with something done by each of them on
     * each side: assignees, a status change by the subcontractor, a priority change by the client, a comment and a
     * file on each side, and time logged by the subcontractor (90 minutes) and the admin (45).
     */
    private function seedActivity(): void
    {
        Storage::fake('attachments');

        $this->project = Project::factory()->create();
        $this->admin = User::factory()->admin()->create(['name' => 'ADMIN-PERSON']);
        $this->client = User::factory()->client($this->project->company)->create(['name' => 'CLIENT-PERSON']);
        $this->subcontractor = User::factory()->subcontractor()->create(['name' => 'SUB-PERSON']);
        $this->project->members()->attach([$this->client->id, $this->subcontractor->id]);

        $list = TaskList::factory()->for($this->project)->create();

        $this->task = app(CreateTask::class)->handle($this->admin, $list, [
            'title' => 'Homepage redesign',
            'assignees' => [$this->client->id, $this->subcontractor->id],
        ]);
        $hidden = app(CreateTask::class)->handle($this->admin, $list, ['title' => 'Internal cleanup']);
        app(UpdateTask::class)->handle($this->admin, $hidden, ['hidden_from_clients' => true, 'hidden_from_subcontractors' => true]);

        app(UpdateTask::class)->handle($this->subcontractor, $this->task, ['status' => 'in_progress']);
        app(UpdateTask::class)->handle($this->client, $this->task, ['priority' => 3]);

        app(PostComment::class)->handle($this->client, $this->task, Side::Client, '<p>CLIENT-SIDE-NOTE</p>');
        app(PostComment::class)->handle($this->subcontractor, $this->task, Side::Subcontractor, '<p>SUB-SIDE-NOTE</p>');

        app(StoreAttachment::class)->handle($this->client, $this->task, AttachmentAudience::Client, ['name' => 'CLIENT-FILE.txt', 'contents' => 'brief']);
        app(StoreAttachment::class)->handle($this->subcontractor, $this->task, AttachmentAudience::Subcontractor, ['name' => 'SUB-FILE.txt', 'contents' => 'notes']);

        app(LogTime::class)->handle($this->subcontractor, $this->task, UserTime::today($this->subcontractor), 90, null, true);
        app(LogTime::class)->handle($this->admin, $this->task, UserTime::today($this->admin), 45, null, true);

        $this->assertSame(1, Activity::query()->where('type', ActivityType::TaskVisibilityChanged)->count());
    }
}
