<?php

namespace Tests\Feature\Time;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ExportOwnTimeTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType}>
     */
    public static function trackers(): array
    {
        return [
            'subcontractor' => [UserType::Subcontractor],
            'admin' => [UserType::Admin],
        ];
    }

    #[DataProvider('trackers')]
    public function test_exports_only_the_viewers_own_entries_between_the_dates(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Homepage hero']);
        $entry = fn (string $date, string $description) => TimeEntry::factory()->for($task)->for($viewer)->create(['spent_on' => $date, 'description' => $description]);
        $entry('2026-10-14', 'BEFORE');
        $entry('2026-10-15', 'FIRST-DAY');
        $entry('2026-11-20', 'LAST-DAY');
        $entry('2026-11-21', 'AFTER');
        $colleague = $this->userOfType(UserType::Subcontractor, $project);
        TimeEntry::factory()->for($task)->for($colleague)->create(['spent_on' => '2026-11-01', 'description' => 'COLLEAGUE']);

        $response = $this->actingAs($viewer)->get(route('time.export', ['from' => '2026-10-15', 'to' => '2026-11-20', 'person' => $colleague->id]));

        $response->assertOk()->assertDownload('my-time-2026-10-15-to-2026-11-20.csv');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Homepage hero', $csv);
        $this->assertMatchesRegularExpression('/FIRST-DAY.*LAST-DAY/s', $csv);

        foreach (['BEFORE', 'AFTER', 'COLLEAGUE', $colleague->name] as $absent) {
            $this->assertStringNotContainsString($absent, $csv);
        }
    }

    public function test_an_entry_on_a_task_the_viewer_can_no_longer_see_keeps_its_time_but_not_the_tasks_details(): void
    {
        $project = Project::factory()->create(['name' => 'SECRET-PROJECT']);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $list = TaskList::factory()->for($project)->create(['name' => 'SECRET-LIST']);
        $task = Task::factory()->for($list)->hiddenFromSubcontractors()->create(['title' => 'SECRET-TITLE']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-10', 'minutes' => 75, 'description' => 'My work']);

        $csv = $this->actingAs($subcontractor)->get(route('time.export', ['from' => '2026-11-01', 'to' => '2026-11-30']))->streamedContent();

        $this->assertStringNotContainsString('SECRET', $csv);
        $this->assertStringNotContainsString($project->company->name, $csv);
        $this->assertStringContainsString('2026-11-10,,,,,"Task no longer available"', $csv);
        $this->assertStringContainsString('"My work",75,1.25', $csv);
    }

    public function test_the_export_does_not_exist_for_clients(): void
    {
        $this->actingAs(User::factory()->client()->create())->get(route('time.export'))->assertNotFound();
    }

    public function test_the_page_asks_for_the_dates_starting_at_the_shown_month(): void
    {
        $this->travelTo('2026-11-26 12:00:00');

        Livewire::actingAs(User::factory()->subcontractor()->create())->test('pages::time.index')
            ->call('openExport')
            ->assertSet('exportFrom', '2026-11-01')
            ->assertSet('exportTo', '2026-11-26')
            ->set('exportTo', '2026-10-01')
            ->call('export')
            ->assertHasErrors('exportTo')
            ->set('exportFrom', '2026-09-01')
            ->call('export')
            ->assertRedirect(route('time.export', ['from' => '2026-09-01', 'to' => '2026-10-01']));
    }
}
