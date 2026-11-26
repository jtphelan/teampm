<?php

namespace Tests\Feature\Projects\Actions\Projects;

use App\Actions\Projects\CreateProject;
use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\TestCase;

class CreateProjectTest extends TestCase
{
    use InteractsWithActions, RefreshDatabase;

    public function test_admin_creates_a_project_for_a_company_with_an_admin_owner(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->admin()->create();

        $project = app(CreateProject::class)->handle($admin, [
            'name' => '  Harbour Rebuild ',
            'description' => '   ',
            'company_id' => (string) $company->id,
            'owner_id' => (string) $owner->id,
            'archived_at' => now(),
        ]);

        $project->refresh();
        $this->assertSame('Harbour Rebuild', $project->name);
        $this->assertNull($project->description);
        $this->assertSame($company->id, $project->company_id);
        $this->assertSame($owner->id, $project->owner_id);
        $this->assertNull($project->archived_at);
    }

    /**
     * @return array<string, array{Closure(): array<string, mixed>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'missing name' => [fn (): array => ['name' => '', 'company_id' => Company::factory()->create()->id], 'name'],
            'archived company' => [fn (): array => ['name' => 'Harbour', 'company_id' => Company::factory()->archived()->create()->id], 'company_id'],
            'client owner' => [fn (): array => [
                'name' => 'Harbour',
                'company_id' => Company::factory()->create()->id,
                'owner_id' => User::factory()->client()->create()->id,
            ], 'owner_id'],
            'deactivated admin owner' => [fn (): array => [
                'name' => 'Harbour',
                'company_id' => Company::factory()->create()->id,
                'owner_id' => User::factory()->admin()->deactivated()->create()->id,
            ], 'owner_id'],
        ];
    }

    /**
     * @param  Closure(): array<string, mixed>  $input
     */
    #[DataProvider('invalidInput')]
    public function test_invalid_input_creates_nothing(Closure $input, string $field): void
    {
        $admin = User::factory()->admin()->create();

        try {
            app(CreateProject::class)->handle($admin, $input());
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(0, Project::query()->count());
    }

    public function test_non_admins_are_forbidden_from_creating_projects(): void
    {
        $company = Company::factory()->create();

        $this->assertDeniedAsForbidden(fn () => app(CreateProject::class)->handle(
            User::factory()->client($company)->create(),
            ['name' => 'Harbour', 'company_id' => $company->id],
        ));
        $this->assertDeniedAsForbidden(fn () => app(CreateProject::class)->handle(
            User::factory()->subcontractor()->create(),
            ['name' => 'Harbour', 'company_id' => $company->id],
        ));

        $this->assertSame(0, Project::query()->count());
    }
}
