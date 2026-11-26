<?php

namespace Tests\Feature\Pages\Projects;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectIndexPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('projects.index'))->assertRedirect(route('login'));
    }

    public function test_admins_see_every_project(): void
    {
        Project::factory()->create(['name' => 'Harbour Rebuild']);
        Project::factory()->create(['name' => 'Orchard Launch']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.index'))
            ->assertOk()
            ->assertSee('Harbour Rebuild')
            ->assertSee('Orchard Launch');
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
    public function test_members_see_only_their_own_projects(UserType $type): void
    {
        $memberProject = Project::factory()->create(['name' => 'Harbour Rebuild']);
        Project::factory()->create(['name' => 'Orchard Launch']);

        $this->actingAs($this->userOfType($type, $memberProject))
            ->get(route('projects.index'))
            ->assertOk()
            ->assertSee('Harbour Rebuild')
            ->assertDontSee('Orchard Launch');
    }
}
