<?php

namespace Tests\Feature\Projects\Actions\TaskLists;

use App\Actions\TaskLists\CreateTaskList;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CreateTaskListTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_creates_a_list_after_the_last_one_and_ignores_other_fields(): void
    {
        $project = Project::factory()->create();
        $otherProject = Project::factory()->create();
        TaskList::factory()->for($project)->create(['position' => 3]);

        $list = app(CreateTaskList::class)->handle(User::factory()->admin()->create(), $project, [
            'name' => '  Launch prep  ',
            'description' => '  Everything before go-live.  ',
            'hidden_from_clients' => '1',
            'project_id' => $otherProject->id,
            'position' => 99,
        ]);

        $list->refresh();
        $this->assertSame('Launch prep', $list->name);
        $this->assertSame('Everything before go-live.', $list->description);
        $this->assertTrue($list->hidden_from_clients);
        $this->assertFalse($list->hidden_from_subcontractors);
        $this->assertSame(4, $list->position);
        $this->assertSame($project->id, $list->project_id);
    }

    public function test_a_name_is_required(): void
    {
        $project = Project::factory()->create();

        try {
            app(CreateTaskList::class)->handle(User::factory()->admin()->create(), $project, ['name' => '   ']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }

        $this->assertSame(0, TaskList::query()->count());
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
    public function test_members_are_forbidden_and_non_members_get_404(UserType $type): void
    {
        $project = Project::factory()->create();

        $this->assertDeniedAsForbidden(fn () => app(CreateTaskList::class)->handle($this->userOfType($type, $project), $project, ['name' => 'Ours']));
        $this->assertDeniedAsNotFound(fn () => app(CreateTaskList::class)->handle($this->userOfType($type), $project, ['name' => 'Theirs']));
        $this->assertSame(0, TaskList::query()->count());
    }
}
