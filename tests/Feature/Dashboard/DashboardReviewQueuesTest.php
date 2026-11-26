<?php

namespace Tests\Feature\Dashboard;

use App\Actions\Dashboard\ReviewQueues;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DashboardReviewQueuesTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_needs_triage_lists_recent_requests_that_still_carry_their_fail_closed_hidden_flag(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $list = TaskList::factory()->for($project)->create();
        $clientRequest = Task::factory()->for($list)->for($client, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Client request', 'created_at' => now()->subDays(30)]);
        $subcontractorRequest = Task::factory()->for($list)->for($subcontractor, 'creator')->hiddenFromClients()->create(['created_at' => now()->subDay()]);
        Task::factory()->for($list)->for($client, 'creator')->create(['title' => 'Already shared request']);
        Task::factory()->for($list)->for($subcontractor, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Hidden from its own side']);
        Task::factory()->for($list)->for($admin, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Admin task kept hidden']);
        Task::factory()->for($list)->for($client, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Old request', 'created_at' => now()->subDays(30)->subSecond()]);
        Task::factory()->for($list)->for($client, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Trashed request'])->delete();
        Task::factory()->for(TaskList::factory()->for(Project::factory()->archived()))->for($client, 'creator')->hiddenFromSubcontractors()->create(['title' => 'Archived project request']);

        $component = Livewire::actingAs($admin)->test('pages::dashboard');

        $this->assertSame([$subcontractorRequest->id, $clientRequest->id], $component->instance()->triage->modelKeys());
        $this->assertSame(2, $component->instance()->triageCount);
        $component->assertSee('Client request')
            ->assertSee('data-hidden-from="subcontractors"', false)
            ->assertSee('data-hidden-from="clients"', false)
            ->assertDontSee(['Already shared request', 'Hidden from its own side', 'Admin task kept hidden', 'Old request', 'Trashed request', 'Archived project request']);
    }

    public function test_in_qa_lists_tasks_waiting_in_qa_most_recently_updated_first(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = User::factory()->admin()->create();
        $list = TaskList::factory()->create();
        $older = Task::factory()->for($list)->inQualityAssurance()->create(['updated_at' => now()->subDay()]);
        $newer = Task::factory()->for($list)->inQualityAssurance()->create(['title' => 'Ready for review']);
        Task::factory()->for($list)->inProgress()->create(['title' => 'Still in progress']);
        Task::factory()->for(TaskList::factory()->for(Project::factory()->archived()))->inQualityAssurance()->create(['title' => 'Archived project QA']);

        $component = Livewire::actingAs($admin)->test('pages::dashboard');

        $this->assertSame([$newer->id, $older->id], $component->instance()->inQualityAssurance->modelKeys());
        $this->assertSame(2, $component->instance()->inQualityAssuranceCount);
        $component->assertSee('Ready for review')
            ->assertDontSee(['Still in progress', 'Archived project QA']);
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
    public function test_only_admins_get_the_review_queues(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $hiddenFlag = $type === UserType::Client ? 'hidden_from_subcontractors' : 'hidden_from_clients';
        Task::factory()->for(TaskList::factory()->for($project))->for($viewer, 'creator')->inQualityAssurance()->create([$hiddenFlag => true]);

        $response = $this->actingAs($viewer)->get(route('dashboard'));

        $response->assertOk()
            ->assertDontSee('data-test="needs-triage"', false)
            ->assertDontSee('data-test="in-qa"', false);
        $this->assertSame([], app(ReviewQueues::class)->needsTriage($viewer)->pluck('id')->all());
        $this->assertSame([], app(ReviewQueues::class)->inQualityAssurance($viewer)->pluck('id')->all());
    }
}
