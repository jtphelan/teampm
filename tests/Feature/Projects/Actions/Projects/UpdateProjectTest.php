<?php

namespace Tests\Feature\Projects\Actions\Projects;

use App\Actions\Projects\UpdateProject;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UpdateProjectTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_changes_the_details_and_omitted_fields_keep_their_value(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['name' => 'Harbour', 'description' => 'Old', 'owner_id' => $owner->id]);
        $companyId = $project->company_id;

        app(UpdateProject::class)->handle($project, ['name' => ' Harbour Rebuild ', 'description' => ''], User::factory()->admin()->create());

        $project->refresh();
        $this->assertSame('Harbour Rebuild', $project->name);
        $this->assertNull($project->description);
        $this->assertSame($owner->id, $project->owner_id);
        $this->assertSame($companyId, $project->company_id);
    }

    public function test_a_project_with_subcontractor_members_only_can_move_to_another_company(): void
    {
        $project = Project::factory()->create();
        $this->userOfType(UserType::Subcontractor, $project);
        $newCompany = Company::factory()->create();

        app(UpdateProject::class)->handle($project, ['company_id' => $newCompany->id], User::factory()->admin()->create());

        $this->assertSame($newCompany->id, $project->refresh()->company_id);
    }

    public function test_a_project_with_client_members_cannot_move_to_another_company(): void
    {
        $project = Project::factory()->create();
        $originalCompanyId = $project->company_id;
        $this->userOfType(UserType::Client, $project);
        $newCompany = Company::factory()->create();

        try {
            app(UpdateProject::class)->handle($project, ['company_id' => $newCompany->id], User::factory()->admin()->create());
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Remove the project’s client members before moving it to another company.'],
                $exception->errors()['company_id'],
            );
        }

        $this->assertSame($originalCompanyId, $project->refresh()->company_id);
    }

    public function test_an_archived_company_and_owner_that_are_already_set_can_be_kept(): void
    {
        $company = Company::factory()->archived()->create();
        $owner = User::factory()->admin()->deactivated()->create();
        $project = Project::factory()->for($company)->create(['owner_id' => $owner->id]);

        app(UpdateProject::class)->handle($project, [
            'name' => 'Renamed',
            'company_id' => $company->id,
            'owner_id' => $owner->id,
        ], User::factory()->admin()->create());

        $this->assertSame('Renamed', $project->refresh()->name);
    }

    public function test_members_are_forbidden_from_changing_a_project(): void
    {
        $project = Project::factory()->create(['name' => 'Harbour']);

        $this->assertDeniedAsForbidden(fn () => app(UpdateProject::class)->handle($project, ['name' => 'Mine'], $this->userOfType(UserType::Client, $project)));
        $this->assertDeniedAsNotFound(fn () => app(UpdateProject::class)->handle($project, ['name' => 'Mine'], $this->userOfType(UserType::Subcontractor)));

        $this->assertSame('Harbour', $project->refresh()->name);
    }
}
