<?php

namespace Tests\Feature\Admin\People;

use App\Actions\Admin\People\UpdateUser;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UpdateUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_updates_a_persons_name_and_timezone(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $subcontractor, [
            'name' => 'Sam Updated',
            'timezone' => 'Europe/Berlin',
        ]);

        $this->assertDatabaseHas('users', ['id' => $subcontractor->id, 'name' => 'Sam Updated', 'timezone' => 'Europe/Berlin']);
    }

    public function test_type_and_email_never_change(): void
    {
        $subcontractor = User::factory()->subcontractor()->create(['email' => 'sam@example.com']);

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $subcontractor, [
            'name' => 'Sam',
            'timezone' => 'UTC',
            'type' => UserType::Admin->value,
            'email' => 'other@example.com',
        ]);

        $this->assertDatabaseHas('users', ['id' => $subcontractor->id, 'type' => UserType::Subcontractor->value, 'email' => 'sam@example.com']);
    }

    public function test_a_subcontractor_gets_a_company_and_keeps_every_project_and_assignment(): void
    {
        $firm = Company::factory()->create();
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->create();
        $project->members()->attach($subcontractor);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $task->assignees()->attach($subcontractor);

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $subcontractor, [
            'name' => 'Sam',
            'timezone' => 'UTC',
            'company_id' => (string) $firm->id,
        ]);

        $this->assertSame($firm->id, $subcontractor->fresh()?->company_id);
        $this->assertTrue($project->members()->whereKey($subcontractor->id)->exists());
        $this->assertTrue($task->assignees()->whereKey($subcontractor->id)->exists());
    }

    public function test_a_subcontractors_company_is_cleared_when_none_is_chosen(): void
    {
        $subcontractor = User::factory()->subcontractor(Company::factory()->create())->create();

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $subcontractor, [
            'name' => 'Sam',
            'timezone' => 'UTC',
            'company_id' => null,
        ]);

        $this->assertNull($subcontractor->fresh()?->company_id);
    }

    public function test_a_subcontractor_cannot_join_an_archived_company(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();

        try {
            app(UpdateUser::class)->handle(User::factory()->admin()->create(), $subcontractor, [
                'name' => 'Sam',
                'timezone' => 'UTC',
                'company_id' => Company::factory()->archived()->create()->id,
            ]);

            $this->fail('An archived company was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['company_id' => ['An archived company can’t take on new subcontractors.']], $exception->errors());
        }

        $this->assertNull($subcontractor->fresh()?->company_id);
    }

    public function test_an_admin_never_gets_a_company(): void
    {
        $admin = User::factory()->admin()->create();

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $admin, [
            'name' => 'Avery',
            'timezone' => 'UTC',
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->assertNull($admin->fresh()?->company_id);
    }

    public function test_moving_a_client_to_another_company_removes_their_memberships_and_assignments_in_other_companies(): void
    {
        $oldCompany = Company::factory()->create();
        $newCompany = Company::factory()->create();
        $oldProject = Project::factory()->for($oldCompany)->create();
        $newProject = Project::factory()->for($newCompany)->create();
        $client = User::factory()->client($oldCompany)->create();
        $oldProject->members()->attach($client);
        $newProject->members()->attach($client);
        $oldTask = Task::factory()->for(TaskList::factory()->for($oldProject))->create();
        $oldTask->assignees()->attach($client);

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $client, [
            'name' => $client->name,
            'timezone' => $client->timezone,
            'company_id' => (string) $newCompany->id,
        ]);

        $this->assertSame($newCompany->id, $client->fresh()?->company_id);
        $this->assertDatabaseMissing('project_user', ['project_id' => $oldProject->id, 'user_id' => $client->id]);
        $this->assertDatabaseHas('project_user', ['project_id' => $newProject->id, 'user_id' => $client->id]);
        $this->assertDatabaseMissing('task_user', ['task_id' => $oldTask->id, 'user_id' => $client->id]);
    }

    public function test_keeping_a_clients_company_keeps_their_memberships(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create();
        $project->members()->attach($client);

        app(UpdateUser::class)->handle(User::factory()->admin()->create(), $client, [
            'name' => 'Casey',
            'timezone' => 'UTC',
            'company_id' => $project->company_id,
        ]);

        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $client->id]);
    }

    public function test_rejects_a_client_without_a_company(): void
    {
        $client = User::factory()->client()->create();

        $errors = $this->validationErrors($client, ['name' => 'Casey', 'timezone' => 'UTC', 'company_id' => '']);

        $this->assertSame([__('Choose the client’s company.')], $errors['company_id'] ?? null);
    }

    public function test_rejects_moving_a_client_to_an_archived_company(): void
    {
        $client = User::factory()->client()->create();
        $originalCompanyId = $client->company_id;

        $errors = $this->validationErrors($client, [
            'name' => 'Casey',
            'timezone' => 'UTC',
            'company_id' => Company::factory()->archived()->create()->id,
        ]);

        $this->assertArrayHasKey('company_id', $errors);
        $this->assertSame($originalCompanyId, $client->fresh()?->company_id);
    }

    public function test_rejects_an_unknown_timezone(): void
    {
        $errors = $this->validationErrors(User::factory()->subcontractor()->create(), ['name' => 'Sam', 'timezone' => 'Mars/Olympus_Mons']);

        $this->assertArrayHasKey('timezone', $errors);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, string>>
     */
    private function validationErrors(User $user, array $input): array
    {
        try {
            app(UpdateUser::class)->handle(User::factory()->admin()->create(), $user, $input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('Expected a validation error.');
    }
}
