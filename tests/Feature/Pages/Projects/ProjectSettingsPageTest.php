<?php

namespace Tests\Feature\Pages\Projects;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectSettingsPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $project = Project::factory()->create();

        $this->get(route('projects.settings', $project))->assertRedirect(route('login'));
    }

    public function test_admins_can_open_project_settings(): void
    {
        $project = Project::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.settings', $project))
            ->assertOk();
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

    /**
     * Members can view the project, so ProjectPolicy::update forbids (403) rather than hides it.
     */
    #[DataProvider('nonAdminTypes')]
    public function test_members_are_forbidden_from_project_settings(UserType $type): void
    {
        $project = Project::factory()->create();

        $this->actingAs($this->userOfType($type, $project))
            ->get(route('projects.settings', $project))
            ->assertForbidden();
    }

    #[DataProvider('nonAdminTypes')]
    public function test_non_members_get_404_on_project_settings(UserType $type): void
    {
        $project = Project::factory()->create();

        $this->actingAs($this->userOfType($type))
            ->get(route('projects.settings', $project))
            ->assertNotFound();
    }
}
