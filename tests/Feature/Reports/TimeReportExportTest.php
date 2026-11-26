<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TimeReportExportTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_downloads_the_months_entries_as_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->for(Company::factory()->create(['name' => 'Acme']))->create(['name' => 'Website']);
        $task = Task::factory()->for(TaskList::factory()->for($project)->create(['name' => 'Design']))->create(['title' => 'Hero, "big" version']);
        $sam = User::factory()->subcontractor()->create(['name' => 'Sam Sub']);
        TimeEntry::factory()->for($task)->for($sam)->create(['spent_on' => '2026-11-30', 'minutes' => 90, 'description' => 'Second']);
        TimeEntry::factory()->for($task)->for($sam)->nonBillable()->create(['spent_on' => '2026-11-02', 'minutes' => 20, 'description' => null]);
        TimeEntry::factory()->for($task)->for($sam)->create(['spent_on' => '2026-12-01', 'minutes' => 999]);

        $response = $this->actingAs($admin)->get(route('reports.time.export', ['month' => '2026-11']));

        $response->assertOk()
            ->assertDownload('time-report-2026-11.csv')
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringStartsWith("\u{FEFF}", $response->streamedContent());
        $this->assertSame([
            ['Date', 'Company', 'Project', 'Task list', 'Task ID', 'Task', 'Person', 'Description', 'Minutes', 'Hours', 'Billable'],
            ['2026-11-02', 'Acme', 'Website', 'Design', (string) $task->id, 'Hero, "big" version', 'Sam Sub', '', '20', '0.33', 'No'],
            ['2026-11-30', 'Acme', 'Website', 'Design', (string) $task->id, 'Hero, "big" version', 'Sam Sub', 'Second', '90', '1.50', 'Yes'],
        ], $this->rows($response));
    }

    public function test_applies_the_report_filters_from_the_query_string(): void
    {
        $admin = User::factory()->admin()->create();
        $sam = User::factory()->subcontractor()->create();
        $project = Project::factory()->create();
        TimeEntry::factory()->for(Task::factory()->for(TaskList::factory()->for($project)))->for($sam)->create(['spent_on' => '2026-11-10', 'description' => 'KEEP']);
        TimeEntry::factory()->for(Task::factory()->for(TaskList::factory()->for($project)))->for($sam)->nonBillable()->create(['spent_on' => '2026-11-10', 'description' => 'NON-BILLABLE']);
        TimeEntry::factory()->for($sam)->create(['spent_on' => '2026-11-10', 'description' => 'OTHER-PROJECT']);
        TimeEntry::factory()->create(['spent_on' => '2026-11-10', 'description' => 'OTHER-PERSON']);

        $response = $this->actingAs($admin)->get(route('reports.time.export', [
            'month' => '2026-11',
            'company' => $project->company_id,
            'project' => $project->id,
            'person' => $sam->id,
            'billable' => 'billable',
        ]));

        $response->assertOk();
        $this->assertSame(['KEEP'], array_column(array_slice($this->rows($response), 1), 7));
    }

    public function test_neutralises_cells_a_spreadsheet_would_run_as_formulas(): void
    {
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->for(Company::factory()->create(['name' => '@Company']))->create(['name' => '+Project']);
        $task = Task::factory()->for(TaskList::factory()->for($project)->create(['name' => "\tList"]))->create(['title' => '=HYPERLINK("http://evil.test","x")']);
        TimeEntry::factory()->for($task)->for(User::factory()->subcontractor()->create(['name' => '-Person']))->create([
            'spent_on' => '2026-11-10',
            'description' => "\rcmd",
        ]);

        $row = $this->rows($this->actingAs($admin)->get(route('reports.time.export', ['month' => '2026-11'])))[1];

        $this->assertSame("'@Company", $row[1]);
        $this->assertSame("'+Project", $row[2]);
        $this->assertSame("'\tList", $row[3]);
        $this->assertSame('\'=HYPERLINK("http://evil.test","x")', $row[5]);
        $this->assertSame("'-Person", $row[6]);
        $this->assertSame("'\rcmd", $row[7]);
    }

    public function test_the_export_does_not_exist_for_clients(): void
    {
        TimeEntry::factory()->create();

        $this->actingAs(User::factory()->client()->create())
            ->get(route('reports.time.export'))
            ->assertNotFound();
    }

    /**
     * @return list<list<string>>
     */
    private function rows(TestResponse $response): array
    {
        $content = (string) preg_replace('/^\x{FEFF}/u', '', $response->streamedContent());
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $rows = [];

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }
}
