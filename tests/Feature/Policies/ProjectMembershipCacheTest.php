<?php

namespace Tests\Feature\Policies;

use App\Actions\Projects\AddProjectMember;
use App\Actions\Projects\RemoveProjectMember;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Policies\Concerns\ProjectMembershipCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectMembershipCacheTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_a_request_looks_up_the_viewers_membership_once(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        Task::factory()->count(3)->for(TaskList::factory()->for($project))->create();
        $membershipQueries = $this->countMembershipQueries();

        $this->actingAs($subcontractor)->get(route('projects.show', $project))->assertOk();

        $this->assertSame(1, $membershipQueries());
    }

    public function test_a_membership_removed_between_requests_takes_effect_on_the_next_request(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $this->actingAs($client)->get(route('projects.show', $project))->assertOk();

        $project->members()->detach($client);

        $this->get(route('projects.show', $project))->assertNotFound();
    }

    public function test_removing_a_member_during_a_request_is_seen_by_later_checks(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        app(ProjectMembershipCache::class)->start();
        $this->assertSame('allowed', $this->outcome($subcontractor, 'view', $project));

        app(RemoveProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertSame('not found', $this->outcome($subcontractor, 'view', $project));
    }

    public function test_adding_a_member_during_a_request_is_seen_by_later_checks(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor);
        app(ProjectMembershipCache::class)->start();
        $this->assertSame('not found', $this->outcome($subcontractor, 'view', $project));

        app(AddProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertSame('allowed', $this->outcome($subcontractor, 'view', $project));
    }

    public function test_outside_a_request_every_check_looks_up_the_membership(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $this->assertSame('allowed', $this->outcome($client, 'view', $project));

        $project->members()->detach($client);

        $this->assertSame('not found', $this->outcome($client, 'view', $project));
    }

    /**
     * Count the membership lookups ChecksProjectAccess runs from now on.
     *
     * @return callable(): int
     */
    private function countMembershipQueries(): callable
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count): void {
            if (str_starts_with($query->sql, 'select exists(select * from "projects" inner join "project_user"')) {
                $count++;
            }
        });

        return function () use (&$count): int {
            return $count;
        };
    }
}
