<?php

namespace Tests\Feature\Projects;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectSettingsManagementTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private function settingsPage(Project $project, ?User $admin = null): Testable
    {
        return Livewire::actingAs($admin ?? User::factory()->admin()->create())
            ->test('pages::projects.settings', ['project' => $project]);
    }

    public function test_admin_saves_the_project_details(): void
    {
        $project = Project::factory()->create(['name' => 'Harbour']);
        $owner = User::factory()->admin()->create();
        $company = Company::factory()->create();

        $this->settingsPage($project)
            ->assertSet('name', 'Harbour')
            ->set('name', 'Harbour Rebuild')
            ->set('description', 'A new marina.')
            ->set('companyId', (string) $company->id)
            ->set('ownerId', (string) $owner->id)
            ->call('save')
            ->assertHasNoErrors();

        $project->refresh();
        $this->assertSame('Harbour Rebuild', $project->name);
        $this->assertSame('A new marina.', $project->description);
        $this->assertSame($company->id, $project->company_id);
        $this->assertSame($owner->id, $project->owner_id);
    }

    public function test_moving_a_project_with_client_members_to_another_company_shows_an_error(): void
    {
        $project = Project::factory()->create();
        $originalCompanyId = $project->company_id;
        $this->userOfType(UserType::Client, $project);

        $this->settingsPage($project)
            ->set('companyId', (string) Company::factory()->create()->id)
            ->call('save')
            ->assertHasErrors('company_id');

        $this->assertSame($originalCompanyId, $project->refresh()->company_id);
    }

    public function test_admin_archives_and_unarchives_the_project(): void
    {
        $project = Project::factory()->create();
        $page = $this->settingsPage($project);

        $page->call('archive')->assertSeeHtml('data-test="archived-callout"');
        $this->assertTrue($project->refresh()->isArchived());

        $page->call('unarchive')->assertDontSeeHtml('data-test="archived-callout"');
        $this->assertFalse($project->refresh()->isArchived());
    }

    public function test_only_the_companys_clients_and_subcontractors_are_offered_as_members(): void
    {
        $project = Project::factory()->create();
        User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        User::factory()->client()->create(['name' => 'Olive Outsider']);
        User::factory()->client($project->company)->deactivated()->create(['name' => 'Dana Departed']);
        User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor']);
        User::factory()->admin()->create(['name' => 'Avery Admin']);

        $this->settingsPage($project)
            ->assertSee(['Casey Client (Client)', 'Sam Subcontractor (Subcontractor)'])
            ->assertDontSee('Olive Outsider')
            ->assertDontSee('Dana Departed')
            ->assertDontSee('Avery Admin (Admin)');
    }

    public function test_admin_adds_a_client_of_the_company_and_a_subcontractor(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $sub = User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor']);

        $this->settingsPage($project)
            ->set('newMemberId', (string) $client->id)
            ->call('addMember')
            ->set('newMemberId', (string) $sub->id)
            ->call('addMember')
            ->assertHasNoErrors()
            ->assertSet('newMemberId', '')
            ->assertSeeHtml('data-member="'.$client->id.'"')
            ->assertSeeHtml('data-member="'.$sub->id.'"');

        $this->assertEqualsCanonicalizing([$client->id, $sub->id], $project->members()->pluck('users.id')->all());
    }

    public function test_adding_a_client_from_another_company_is_refused(): void
    {
        $project = Project::factory()->create();
        $outsider = User::factory()->client()->create();

        $this->settingsPage($project)
            ->set('newMemberId', (string) $outsider->id)
            ->call('addMember')
            ->assertHasErrors('member');

        $this->assertSame(0, $project->members()->count());
    }

    public function test_adding_without_choosing_a_person_shows_an_error(): void
    {
        $project = Project::factory()->create();

        $this->settingsPage($project)
            ->call('addMember')
            ->assertHasErrors(['member' => 'Choose a person to add.']);
    }

    public function test_admin_removes_a_member_who_is_unassigned_from_the_projects_tasks(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $task->assignees()->attach($sub);

        $this->settingsPage($project)
            ->call('removeMember', $sub->id)
            ->assertDontSeeHtml('data-member="'.$sub->id.'"');

        $this->assertSame(0, $project->members()->count());
        $this->assertSame(0, $task->assignees()->count());
    }

    public function test_removing_a_member_warns_how_many_of_the_projects_tasks_they_lose(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $busy = User::factory()->subcontractor()->create(['name' => 'Busy Sub']);
        $idle = User::factory()->subcontractor()->create(['name' => 'Idle Sub']);
        $project->members()->attach([$busy->id, $idle->id]);
        $busy->assignedTasks()->attach(Task::factory()->count(2)->for($list)->create());
        $busy->assignedTasks()->attach(Task::factory()->create());

        $this->settingsPage($project)
            ->assertSee('Busy Sub is assigned to 2 tasks in this project')
            ->assertSee('Idle Sub isn’t assigned to any tasks in this project');
    }

    public function test_starred_admins_are_not_listed_as_members(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $project->members()->attach($admin, ['starred_at' => now()]);

        $this->settingsPage($project, $admin)
            ->assertDontSeeHtml('data-member="'.$admin->id.'"')
            ->assertSee('No clients or subcontractors are members yet.');
    }
}
