<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TimeReportPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_the_months_totals_groups_and_entries_with_real_names(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->for(Company::factory()->create(['name' => 'Acme']))->create(['name' => 'Website']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Hero banner']);
        $sam = User::factory()->subcontractor()->create(['name' => 'Sam Sub']);
        TimeEntry::factory()->for($task)->for($sam)->create(['spent_on' => '2026-11-02', 'minutes' => 90, 'description' => 'BILLABLE-WORK']);
        TimeEntry::factory()->for($task)->for($sam)->nonBillable()->create(['spent_on' => '2026-11-03', 'minutes' => 30]);
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-10-31', 'minutes' => 999, 'description' => 'OCTOBER']);

        $this->actingAs($admin)->get(route('reports.time'))
            ->assertOk()
            ->assertSeeInOrder(['Total hours', '2.00', 'Billable hours', '1.50', 'Non-billable hours', '0.50', 'Entries', '2'])
            ->assertSeeInOrder(['Website', 'Acme', '2.00', '2:00', 'Hero banner', '2.00', '2:00'])
            ->assertSee('Sam Sub')
            ->assertSee('BILLABLE-WORK')
            ->assertDontSee('OCTOBER')
            ->assertDontSee('data-masked', false);
    }

    public function test_keeps_the_filters_in_the_query_string_and_the_export_link(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->create();
        $sam = User::factory()->subcontractor()->create();
        TimeEntry::factory()->for(Task::factory()->for(TaskList::factory()->for($project)))->for($sam)->create(['spent_on' => '2026-10-10', 'minutes' => 45]);

        Livewire::withQueryParams(['month' => '2026-10', 'project' => (string) $project->id, 'person' => (string) $sam->id, 'billable' => 'billable', 'group' => 'person'])
            ->actingAs($admin)
            ->test('pages::reports.time')
            ->assertSet('month', '2026-10')
            ->assertSet('groupBy', 'person')
            ->assertSee('October 2026')
            ->assertSee('0.75')
            ->assertSee(e(route('reports.time.export', ['month' => '2026-10', 'project' => $project->id, 'person' => $sam->id, 'billable' => 'billable'])), false);
    }

    public function test_choosing_another_company_clears_a_project_outside_it(): void
    {
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->create();
        $otherCompany = Company::factory()->create();

        Livewire::actingAs($admin)->test('pages::reports.time')
            ->set('projectId', (string) $project->id)
            ->set('companyId', (string) $project->company_id)
            ->assertSet('projectId', (string) $project->id)
            ->set('companyId', (string) $otherCompany->id)
            ->assertSet('projectId', '');
    }

    public function test_malformed_query_values_fall_back_to_the_defaults(): void
    {
        $admin = User::factory()->admin()->create();

        Livewire::withQueryParams(['month' => 'soon', 'company' => 'abc', 'billable' => 'maybe', 'group' => 'tag'])
            ->actingAs($admin)
            ->test('pages::reports.time')
            ->assertOk()
            ->assertSet('month', '')
            ->assertSet('companyId', '')
            ->assertSet('billable', 'all')
            ->assertSet('groupBy', 'project');
    }
}
