<?php

namespace Tests\Feature\Policies;

use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskListPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, bool, ?Side, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, list hidden from clients' => [UserType::Admin, false, Side::Client, 'allowed'],
            'admin, list hidden from subs' => [UserType::Admin, false, Side::Subcontractor, 'allowed'],
            'client member, open list' => [UserType::Client, true, null, 'allowed'],
            'client member, list hidden from clients' => [UserType::Client, true, Side::Client, 'not found'],
            'client member, list hidden from subs' => [UserType::Client, true, Side::Subcontractor, 'allowed'],
            'client, not a member' => [UserType::Client, false, null, 'not found'],
            'sub member, open list' => [UserType::Subcontractor, true, null, 'allowed'],
            'sub member, list hidden from subs' => [UserType::Subcontractor, true, Side::Subcontractor, 'not found'],
            'sub member, list hidden from clients' => [UserType::Subcontractor, true, Side::Client, 'allowed'],
            'sub, not a member' => [UserType::Subcontractor, false, null, 'not found'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_follows_membership_and_hidden_flags(UserType $type, bool $isMember, ?Side $hiddenFrom, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $factory = TaskList::factory()->for($project);
        $factory = match ($hiddenFrom) {
            Side::Client => $factory->hiddenFromClients(),
            Side::Subcontractor => $factory->hiddenFromSubcontractors(),
            null => $factory,
        };
        $list = $factory->create();

        $this->assertSame($expected, $this->outcome($user, 'view', $list));
    }

    /**
     * @return array<string, array{string, UserType, bool, string}>
     */
    public static function managementMatrix(): array
    {
        $cases = [];

        foreach (['create', 'reorder', 'update', 'delete'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, false, 'allowed'];
            $cases["{$ability}: client member"] = [$ability, UserType::Client, true, 'forbidden'];
            $cases["{$ability}: sub member"] = [$ability, UserType::Subcontractor, true, 'forbidden'];
            $cases["{$ability}: client, not a member"] = [$ability, UserType::Client, false, 'not found'];
            $cases["{$ability}: sub, not a member"] = [$ability, UserType::Subcontractor, false, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('managementMatrix')]
    public function test_only_admins_manage_lists(string $ability, UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $arguments = in_array($ability, ['create', 'reorder'], true)
            ? [TaskList::class, $project]
            : TaskList::factory()->for($project)->create();

        $this->assertSame($expected, $this->outcome($user, $ability, $arguments));
    }

    public function test_admin_cannot_delete_a_list_that_still_has_tasks(): void
    {
        $admin = User::factory()->admin()->create();
        $list = TaskList::factory()->create();
        Task::factory()->for($list)->create();

        $this->assertSame('forbidden', $this->outcome($admin, 'delete', $list));
    }

    public function test_admin_cannot_delete_a_list_whose_only_tasks_are_trashed(): void
    {
        $admin = User::factory()->admin()->create();
        $list = TaskList::factory()->create();
        Task::factory()->for($list)->create()->delete();

        $this->assertSame('forbidden', $this->outcome($admin, 'delete', $list));
    }
}
