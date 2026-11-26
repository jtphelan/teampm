<?php

namespace Tests\Feature\Projects;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectCardsTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * A project owned by an admin, with a client and a subcontractor member, and tasks split across the sides:
     * clients can view 3 tasks (1 completed) and subcontractors 5 tasks (2 completed).
     */
    private function sideSplitProject(): Project
    {
        $owner = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $project = Project::factory()->create(['name' => 'Harbour Rebuild', 'owner_id' => $owner->id]);
        $project->members()->attach([
            User::factory()->client($project->company)->create(['name' => 'Casey Client'])->id,
            User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor'])->id,
        ]);

        $list = TaskList::factory()->for($project)->create();
        $subList = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $clientList = TaskList::factory()->for($project)->hiddenFromSubcontractors()->create();

        Task::factory()->for($list)->completed()->create();
        Task::factory()->for($list)->create();
        Task::factory()->for($list)->hiddenFromClients()->completed()->create();
        Task::factory()->for($list)->hiddenFromClients()->create();
        Task::factory()->for($subList)->create();
        Task::factory()->for($clientList)->create();
        Task::factory()->for($list)->create()->delete();

        return $project;
    }

    public function test_client_card_counts_only_visible_tasks_and_hides_subcontractors(): void
    {
        $project = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('projects.index'))
            ->assertOk()
            ->assertSee(['Harbour Rebuild', $project->company->name, 'Completed tasks: 1 / 3', 'Avery Admin', 'Casey Client'])
            ->assertDontSee('Sam Subcontractor');
    }

    public function test_subcontractor_card_counts_only_visible_tasks_and_hides_clients(): void
    {
        $project = $this->sideSplitProject();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('projects.index'))
            ->assertOk()
            ->assertSee(['Harbour Rebuild', $project->company->name, 'Completed tasks: 2 / 5', 'Avery Admin', 'Sam Subcontractor'])
            ->assertDontSee('Casey Client');
    }

    public function test_admin_card_counts_every_live_task_and_shows_everyone(): void
    {
        $project = $this->sideSplitProject();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::projects.index')
            ->assertSee(['Completed tasks: 2 / 6', 'Avery Admin', 'Casey Client', 'Sam Subcontractor'])
            ->assertSeeHtml('href="'.route('projects.settings', $project).'"');
    }

    public function test_starred_projects_come_first_then_by_name(): void
    {
        $client = User::factory()->client()->create();
        $alpha = Project::factory()->for($client->company)->create(['name' => 'Alpha']);
        $zulu = Project::factory()->for($client->company)->create(['name' => 'Zulu']);
        $mike = Project::factory()->for($client->company)->create(['name' => 'Mike']);
        $alpha->members()->attach($client);
        $mike->members()->attach($client);
        $zulu->members()->attach($client, ['starred_at' => now()]);

        Livewire::actingAs($client)
            ->test('pages::projects.index')
            ->assertSeeInOrder(['Zulu', 'Alpha', 'Mike']);
    }

    public function test_toggling_a_star_stars_and_unstars_a_project(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $page = Livewire::actingAs($client)->test('pages::projects.index');

        $page->call('toggleStar', $project->id);
        $this->assertNotNull($project->members()->whereKey($client->id)->value('starred_at'));

        $page->call('toggleStar', $project->id);
        $this->assertNull($project->members()->whereKey($client->id)->value('starred_at'));
    }

    public function test_starring_a_project_the_viewer_cannot_see_gets_404(): void
    {
        $project = Project::factory()->create();

        Livewire::actingAs($this->userOfType(UserType::Subcontractor))
            ->test('pages::projects.index')
            ->call('toggleStar', $project->id)
            ->assertNotFound();

        $this->assertSame(0, $project->members()->count());
    }

    public function test_search_matches_project_and_company_names(): void
    {
        $acme = Company::factory()->create(['name' => 'Acme Builders']);
        Project::factory()->for($acme)->create(['name' => 'Harbour Rebuild']);
        Project::factory()->create(['name' => 'Orchard Launch']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::projects.index')
            ->set('search', 'acme')
            ->assertSee('Harbour Rebuild')
            ->assertDontSee('Orchard Launch')
            ->set('search', 'orch')
            ->assertSee('Orchard Launch')
            ->assertDontSee('Harbour Rebuild')
            ->set('search', 'nothing like it')
            ->assertSee('No projects match your search.');
    }

    public function test_archived_projects_show_only_with_the_archived_toggle(): void
    {
        Project::factory()->create(['name' => 'Harbour Rebuild']);
        Project::factory()->archived()->create(['name' => 'Old Orchard']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::projects.index')
            ->assertSee('Harbour Rebuild')
            ->assertDontSee('Old Orchard')
            ->set('archived', true)
            ->assertSee('Old Orchard')
            ->assertDontSee('Harbour Rebuild');
    }

    public function test_admin_creates_a_project_from_the_modal(): void
    {
        $company = Company::factory()->create(['name' => 'Acme Builders']);
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test('pages::projects.index')
            ->assertSet('newProjectOwnerId', (string) $admin->id)
            ->set('newProjectName', 'Harbour Rebuild')
            ->set('newProjectCompanyId', (string) $company->id)
            ->set('newProjectDescription', 'A new marina.')
            ->call('createProject')
            ->assertHasNoErrors()
            ->assertRedirect(route('projects.show', Project::query()->sole()));

        $project = Project::query()->sole();
        $this->assertSame('Harbour Rebuild', $project->name);
        $this->assertSame($company->id, $project->company_id);
        $this->assertSame($admin->id, $project->owner_id);
    }

    public function test_create_project_shows_validation_errors_under_the_fields(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::projects.index')
            ->call('createProject')
            ->assertHasErrors(['name', 'company_id']);

        $this->assertSame(0, Project::query()->count());
    }

    public function test_non_admins_get_no_create_button_and_are_forbidden_from_creating(): void
    {
        $company = Company::factory()->create();
        $client = User::factory()->client($company)->create();

        Livewire::actingAs($client)
            ->test('pages::projects.index')
            ->assertDontSee('Create project')
            ->set('newProjectName', 'Sneaky')
            ->set('newProjectCompanyId', (string) $company->id)
            ->call('createProject')
            ->assertForbidden();

        $this->assertSame(0, Project::query()->count());
    }
}
