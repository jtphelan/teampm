<?php

namespace Tests\Feature\Projects\Actions\Projects;

use App\Actions\Projects\ArchiveProject;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ArchiveProjectTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_archives_and_unarchives_a_project(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        app(ArchiveProject::class)->handle($project, true, $admin);

        $this->assertSame(now()->toDateTimeString(), $project->refresh()->archived_at?->toDateTimeString());

        app(ArchiveProject::class)->handle($project, false, $admin);

        $this->assertNull($project->refresh()->archived_at);
    }

    public function test_archiving_an_archived_project_keeps_its_original_date(): void
    {
        $project = Project::factory()->create(['archived_at' => now()->subMonth()->startOfSecond()]);
        $archivedAt = $project->archived_at?->toDateTimeString();

        app(ArchiveProject::class)->handle($project, true, User::factory()->admin()->create());

        $this->assertSame($archivedAt, $project->refresh()->archived_at?->toDateTimeString());
    }

    public function test_members_are_forbidden_from_archiving_a_project(): void
    {
        $project = Project::factory()->create();

        $this->assertDeniedAsForbidden(fn () => app(ArchiveProject::class)->handle($project, true, $this->userOfType(UserType::Client, $project)));
        $this->assertDeniedAsForbidden(fn () => app(ArchiveProject::class)->handle($project, true, $this->userOfType(UserType::Subcontractor, $project)));

        $this->assertNull($project->refresh()->archived_at);
    }
}
