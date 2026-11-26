<?php

namespace Tests\Feature\Actions\Projects;

use App\Actions\Projects\ToggleProjectStar;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ToggleProjectStarTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_member_stars_and_unstars_a_project_while_staying_a_member(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $toggle = app(ToggleProjectStar::class);

        $this->assertTrue($toggle->handle($project, $client));
        $this->assertDatabaseHas('project_user', ['user_id' => $client->id, 'starred_at' => now()]);

        $this->assertFalse($toggle->handle($project, $client));
        $this->assertDatabaseHas('project_user', ['user_id' => $client->id, 'starred_at' => null]);
    }

    public function test_admin_star_lives_on_a_row_that_exists_only_while_starred(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $toggle = app(ToggleProjectStar::class);

        $this->assertTrue($toggle->handle($project, $admin));
        $this->assertDatabaseHas('project_user', ['user_id' => $admin->id, 'starred_at' => now()]);

        $this->assertFalse($toggle->handle($project, $admin));
        $this->assertDatabaseMissing('project_user', ['user_id' => $admin->id]);
    }

    public function test_hides_the_project_from_non_members(): void
    {
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->create();

        $this->assertDeniedAsNotFound(fn () => app(ToggleProjectStar::class)->handle($project, $subcontractor));
        $this->assertDatabaseCount('project_user', 0);
    }
}
