<?php

namespace Tests\Feature\Reports;

use App\Actions\Time\BuildTimeReport;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class BuildTimeReportTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_totals_include_the_first_and_last_day_of_the_month_only(): void
    {
        $admin = User::factory()->admin()->create();
        TimeEntry::factory()->create(['spent_on' => '2026-10-31', 'minutes' => 1000]);
        TimeEntry::factory()->create(['spent_on' => '2026-11-01', 'minutes' => 60]);
        TimeEntry::factory()->create(['spent_on' => '2026-11-30', 'minutes' => 30]);
        TimeEntry::factory()->nonBillable()->create(['spent_on' => '2026-11-30', 'minutes' => 15]);
        TimeEntry::factory()->create(['spent_on' => '2026-12-01', 'minutes' => 1000]);

        $report = app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11']);

        $this->assertSame(
            ['minutes' => 105, 'billable_minutes' => 90, 'non_billable_minutes' => 15, 'entries' => 3],
            $report->totals(),
        );
    }

    public function test_handles_february_in_a_leap_year(): void
    {
        $admin = User::factory()->admin()->create();
        TimeEntry::factory()->create(['spent_on' => '2028-02-29', 'minutes' => 20]);
        TimeEntry::factory()->create(['spent_on' => '2028-03-01', 'minutes' => 1000]);

        $report = app(BuildTimeReport::class)->handle($admin, ['month' => '2028-02']);

        $this->assertSame(20, $report->totals()['minutes']);
        $this->assertCount(29, $report->dailySeries());
    }

    public function test_filters_by_company_project_person_and_billable(): void
    {
        $admin = User::factory()->admin()->create();
        $acme = Company::factory()->create();
        $acmeSite = Project::factory()->for($acme)->create();
        $acmeApp = Project::factory()->for($acme)->create();
        $otherProject = Project::factory()->create();
        $sam = User::factory()->subcontractor()->create();
        $kim = User::factory()->subcontractor()->create();
        TimeEntry::factory()->for($this->taskIn($acmeSite))->for($sam)->create(['spent_on' => '2026-11-10', 'minutes' => 10]);
        TimeEntry::factory()->for($this->taskIn($acmeSite))->for($kim)->nonBillable()->create(['spent_on' => '2026-11-10', 'minutes' => 20]);
        TimeEntry::factory()->for($this->taskIn($acmeApp))->for($sam)->create(['spent_on' => '2026-11-10', 'minutes' => 40]);
        TimeEntry::factory()->for($this->taskIn($otherProject))->for($sam)->create(['spent_on' => '2026-11-10', 'minutes' => 80]);
        $minutes = fn (array $filters): int => app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11', ...$filters])->totals()['minutes'];

        $this->assertSame(150, $minutes([]));
        $this->assertSame(70, $minutes(['company_id' => (string) $acme->id]));
        $this->assertSame(30, $minutes(['project_id' => $acmeSite->id]));
        $this->assertSame(130, $minutes(['user_id' => (string) $sam->id]));
        $this->assertSame(130, $minutes(['billable' => 'billable']));
        $this->assertSame(20, $minutes(['billable' => 'non_billable']));
        $this->assertSame(10, $minutes(['company_id' => $acme->id, 'project_id' => $acmeSite->id, 'user_id' => $sam->id, 'billable' => 'billable']));
        $this->assertSame(0, $minutes(['company_id' => $acme->id, 'project_id' => $otherProject->id]));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedFilters(): array
    {
        return [
            'not a month' => [['month' => '2026-13', 'billable' => 'everything']],
            'not ids' => [['company_id' => 'abc', 'project_id' => '-3', 'user_id' => ['1']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    #[DataProvider('malformedFilters')]
    public function test_malformed_filters_fall_back_to_the_defaults(array $filters): void
    {
        $this->travelTo('2026-12-01 03:00:00');
        $admin = User::factory()->admin()->create(['timezone' => 'America/Chicago']);
        TimeEntry::factory()->create(['spent_on' => '2026-11-15', 'minutes' => 25]);

        $report = app(BuildTimeReport::class)->handle($admin, $filters);

        $this->assertSame('2026-11', $report->month->format('Y-m'));
        $this->assertNull($report->companyId);
        $this->assertNull($report->projectId);
        $this->assertNull($report->userId);
        $this->assertSame('all', $report->billable);
        $this->assertSame(25, $report->totals()['minutes']);
    }

    public function test_leaves_out_time_on_trashed_tasks(): void
    {
        $admin = User::factory()->admin()->create();
        $trashedTask = Task::factory()->create();
        TimeEntry::factory()->for($trashedTask)->create(['spent_on' => '2026-11-10', 'minutes' => 500]);
        TimeEntry::factory()->create(['spent_on' => '2026-11-10', 'minutes' => 5]);
        $trashedTask->delete();

        $report = app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11']);

        $this->assertSame(5, $report->totals()['minutes']);
        $this->assertSame(1, $report->entries()->total());
    }

    public function test_groups_totals_by_project_and_task(): void
    {
        $admin = User::factory()->admin()->create();
        $alpha = Project::factory()->for(Company::factory()->create(['name' => 'Acme']))->create(['name' => 'Alpha site']);
        $beta = Project::factory()->for(Company::factory()->create(['name' => 'Bolt']))->create(['name' => 'Beta app']);
        $list = TaskList::factory()->for($alpha)->create();
        $design = Task::factory()->for($list)->create(['title' => 'Design']);
        $build = Task::factory()->for($list)->create(['title' => 'Build']);
        $launch = $this->taskIn($beta);
        TimeEntry::factory()->for($design)->create(['spent_on' => '2026-11-02', 'minutes' => 30]);
        TimeEntry::factory()->for($design)->nonBillable()->create(['spent_on' => '2026-11-03', 'minutes' => 15]);
        TimeEntry::factory()->for($build)->create(['spent_on' => '2026-11-03', 'minutes' => 60]);
        TimeEntry::factory()->for($launch)->create(['spent_on' => '2026-11-04', 'minutes' => 90]);

        $groups = app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11'])->byProjectAndTask();

        $this->assertSame(['Alpha site', 'Beta app'], array_map(fn (array $group): string => $group['project']->name, $groups));
        $this->assertSame([105, 90, 3], [$groups[0]['minutes'], $groups[0]['billable_minutes'], $groups[0]['entries']]);
        $this->assertSame(
            [['Build', 60, 60], ['Design', 45, 30]],
            array_map(fn (array $row): array => [$row['task']->title, $row['minutes'], $row['billable_minutes']], $groups[0]['tasks']),
        );
        $this->assertSame([90, 90, 1], [$groups[1]['minutes'], $groups[1]['billable_minutes'], $groups[1]['entries']]);
    }

    public function test_groups_totals_by_person_and_by_company(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
        $sub = User::factory()->subcontractor()->create(['name' => 'Sam Sub']);
        $acme = Project::factory()->for(Company::factory()->create(['name' => 'Acme']))->create();
        $acmeTwo = Project::factory()->for($acme->company)->create();
        $bolt = Project::factory()->for(Company::factory()->create(['name' => 'Bolt']))->create();
        TimeEntry::factory()->for($this->taskIn($acme))->for($sub)->create(['spent_on' => '2026-11-05', 'minutes' => 20]);
        TimeEntry::factory()->for($this->taskIn($acmeTwo))->for($admin)->nonBillable()->create(['spent_on' => '2026-11-05', 'minutes' => 40]);
        TimeEntry::factory()->for($this->taskIn($bolt))->for($sub)->create(['spent_on' => '2026-11-06', 'minutes' => 100]);
        $report = app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11']);

        $byPerson = $report->byPerson();
        $byCompany = $report->byCompany();

        $this->assertSame(
            [['Ada Admin', 40, 0, 1], ['Sam Sub', 120, 120, 2]],
            array_map(fn (array $row): array => [$row['user']->name, $row['minutes'], $row['billable_minutes'], $row['entries']], $byPerson),
        );
        $this->assertSame(
            [['Acme', 60, 20, 2], ['Bolt', 100, 100, 1]],
            array_map(fn (array $row): array => [$row['company']->name, $row['minutes'], $row['billable_minutes'], $row['entries']], $byCompany),
        );
    }

    public function test_daily_series_covers_every_day_with_billable_and_non_billable_hours(): void
    {
        $admin = User::factory()->admin()->create();
        TimeEntry::factory()->create(['spent_on' => '2026-11-01', 'minutes' => 90]);
        TimeEntry::factory()->nonBillable()->create(['spent_on' => '2026-11-01', 'minutes' => 20]);
        TimeEntry::factory()->create(['spent_on' => '2026-11-30', 'minutes' => 45]);

        $series = app(BuildTimeReport::class)->handle($admin, ['month' => '2026-11'])->dailySeries();

        $this->assertCount(30, $series);
        $this->assertSame(['date' => '2026-11-01', 'billable' => 1.5, 'non_billable' => 0.33], $series[0]);
        $this->assertSame(['date' => '2026-11-02', 'billable' => 0.0, 'non_billable' => 0.0], $series[1]);
        $this->assertSame(['date' => '2026-11-30', 'billable' => 0.75, 'non_billable' => 0.0], $series[29]);
    }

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

    #[DataProvider('nonAdminTypes')]
    public function test_reports_do_not_exist_for_non_admins(UserType $type): void
    {
        $this->assertDeniedAsNotFound(fn () => app(BuildTimeReport::class)->handle($this->userOfType($type), []));
    }
}
