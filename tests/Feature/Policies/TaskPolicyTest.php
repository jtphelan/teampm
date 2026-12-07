<?php

namespace Tests\Feature\Policies;

use App\Enums\Side;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, bool, ?Side, ?Side, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, not a member' => [UserType::Admin, false, null, null, 'allowed'],
            'admin, task hidden from clients' => [UserType::Admin, false, Side::Client, null, 'allowed'],
            'admin, task hidden from subs' => [UserType::Admin, false, Side::Subcontractor, null, 'allowed'],
            'admin, list hidden from clients' => [UserType::Admin, false, null, Side::Client, 'allowed'],
            'admin, list hidden from subs' => [UserType::Admin, false, null, Side::Subcontractor, 'allowed'],
            'client member' => [UserType::Client, true, null, null, 'allowed'],
            'client member, task hidden from clients' => [UserType::Client, true, Side::Client, null, 'not found'],
            'client member, list hidden from clients' => [UserType::Client, true, null, Side::Client, 'not found'],
            'client member, task hidden from subs' => [UserType::Client, true, Side::Subcontractor, null, 'allowed'],
            'client member, list hidden from subs' => [UserType::Client, true, null, Side::Subcontractor, 'allowed'],
            'client, not a member' => [UserType::Client, false, null, null, 'not found'],
            'sub member' => [UserType::Subcontractor, true, null, null, 'allowed'],
            'sub member, task hidden from subs' => [UserType::Subcontractor, true, Side::Subcontractor, null, 'not found'],
            'sub member, list hidden from subs' => [UserType::Subcontractor, true, null, Side::Subcontractor, 'not found'],
            'sub member, task hidden from clients' => [UserType::Subcontractor, true, Side::Client, null, 'allowed'],
            'sub member, list hidden from clients' => [UserType::Subcontractor, true, null, Side::Client, 'allowed'],
            'sub, not a member' => [UserType::Subcontractor, false, null, null, 'not found'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_follows_membership_and_hidden_flags(UserType $type, bool $isMember, ?Side $taskHiddenFrom, ?Side $listHiddenFrom, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $task = $this->taskIn($project, $taskHiddenFrom, $listHiddenFrom);

        $this->assertSame($expected, $this->outcome($user, 'view', $task));
    }

    public function test_client_of_the_same_company_who_is_not_a_member_cannot_view_tasks(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create();
        $task = $this->taskIn($project);

        $this->assertSame('not found', $this->outcome($client, 'view', $task));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function userTypes(): array
    {
        return [
            'admin' => [UserType::Admin],
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('userTypes')]
    public function test_trashed_task_is_not_found_for_everyone(UserType $type): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = $this->taskIn($project);
        $task->delete();

        $this->assertSame('not found', $this->outcome($user, 'view', $task));
    }

    public function test_deactivated_admin_cannot_view_tasks(): void
    {
        $admin = User::factory()->admin()->deactivated()->create();
        $task = Task::factory()->create();

        $this->assertSame('not found', $this->outcome($admin, 'view', $task));
    }

    /**
     * @return array<string, array{UserType, bool, string}>
     */
    public static function createMatrix(): array
    {
        return [
            'admin, not a member' => [UserType::Admin, false, 'allowed'],
            'client member' => [UserType::Client, true, 'allowed'],
            'sub member' => [UserType::Subcontractor, true, 'allowed'],
            'client, not a member' => [UserType::Client, false, 'not found'],
            'sub, not a member' => [UserType::Subcontractor, false, 'not found'],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_create_requires_access_to_the_project(UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, 'create', [Task::class, $project]));
    }

    /**
     * Every editable field against each user type, as creator and as non-creator.
     *
     * @return array<string, array{UserType, bool, string, string}>
     */
    public static function updateFieldMatrix(): array
    {
        $fields = [
            'title', 'client_description', 'subcontractor_description', 'status', 'priority', 'due_on',
            'estimated_minutes', 'hidden_from_clients', 'hidden_from_subcontractors', 'task_list_id', 'position',
            'assignees', 'tags',
        ];

        $allowedFields = [
            'admin as creator' => [UserType::Admin, true, $fields],
            'admin' => [UserType::Admin, false, $fields],
            'client as creator' => [UserType::Client, true, ['title', 'client_description', 'priority', 'due_on', 'assignees', 'tags']],
            'client' => [UserType::Client, false, ['priority', 'due_on', 'assignees', 'tags']],
            'sub as creator' => [UserType::Subcontractor, true, ['status', 'title', 'subcontractor_description', 'assignees', 'tags']],
            'sub' => [UserType::Subcontractor, false, ['status', 'assignees', 'tags']],
        ];

        $cases = [];

        foreach ($allowedFields as $label => [$type, $isCreator, $allowed]) {
            foreach ($fields as $field) {
                $cases["{$label}: {$field}"] = [$type, $isCreator, $field, in_array($field, $allowed, true) ? 'allowed' : 'forbidden'];
            }
        }

        return $cases;
    }

    #[DataProvider('updateFieldMatrix')]
    public function test_update_field_allowlist(UserType $type, bool $isCreator, string $field, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = Task::factory()
            ->for(TaskList::factory()->for($project))
            ->for($isCreator ? $user : User::factory()->admin()->create(), 'creator')
            ->create();

        $this->assertSame($expected, $this->outcome($user, 'updateField', [$task, $field]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownFields(): array
    {
        return [
            'project' => ['project_id'],
            'creator' => ['creator_id'],
            'completion time' => ['completed_at'],
            'empty' => [''],
        ];
    }

    #[DataProvider('unknownFields')]
    public function test_update_field_rejects_unknown_fields_even_for_admins(string $field): void
    {
        $admin = User::factory()->admin()->create();
        $task = Task::factory()->for($admin, 'creator')->create();

        $this->assertSame('forbidden', $this->outcome($admin, 'updateField', [$task, $field]));
    }

    public function test_update_field_is_not_found_when_the_creator_can_no_longer_view_the_task(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()
            ->for(TaskList::factory()->for($project))
            ->for($client, 'creator')
            ->hiddenFromClients()
            ->create();

        $this->assertSame('not found', $this->outcome($client, 'updateField', [$task, 'title']));
    }

    /**
     * @return array<string, array{UserType, TaskStatus, TaskStatus, string}>
     */
    public static function updateStatusMatrix(): array
    {
        return [
            'admin completes' => [UserType::Admin, TaskStatus::QualityAssurance, TaskStatus::Completed, 'allowed'],
            'admin reopens' => [UserType::Admin, TaskStatus::Completed, TaskStatus::InProgress, 'allowed'],
            'client starts' => [UserType::Client, TaskStatus::NotStarted, TaskStatus::InProgress, 'forbidden'],
            'client completes' => [UserType::Client, TaskStatus::QualityAssurance, TaskStatus::Completed, 'forbidden'],
            'sub starts' => [UserType::Subcontractor, TaskStatus::NotStarted, TaskStatus::InProgress, 'allowed'],
            'sub sends to QA' => [UserType::Subcontractor, TaskStatus::InProgress, TaskStatus::QualityAssurance, 'allowed'],
            'sub moves back from QA' => [UserType::Subcontractor, TaskStatus::QualityAssurance, TaskStatus::NotStarted, 'allowed'],
            'sub completes' => [UserType::Subcontractor, TaskStatus::QualityAssurance, TaskStatus::Completed, 'forbidden'],
            'sub completes from not started' => [UserType::Subcontractor, TaskStatus::NotStarted, TaskStatus::Completed, 'forbidden'],
            'sub reopens to in progress' => [UserType::Subcontractor, TaskStatus::Completed, TaskStatus::InProgress, 'forbidden'],
            'sub reopens to QA' => [UserType::Subcontractor, TaskStatus::Completed, TaskStatus::QualityAssurance, 'forbidden'],
            'sub reopens to not started' => [UserType::Subcontractor, TaskStatus::Completed, TaskStatus::NotStarted, 'forbidden'],
        ];
    }

    #[DataProvider('updateStatusMatrix')]
    public function test_update_status_transitions(UserType $type, TaskStatus $from, TaskStatus $to, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['status' => $from]);

        $this->assertSame($expected, $this->outcome($user, 'updateStatus', [$task, $to]));
    }

    public function test_update_status_is_not_found_for_a_sub_who_cannot_view_the_task(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();

        $this->assertSame('not found', $this->outcome($sub, 'updateStatus', [$task, TaskStatus::InProgress]));
    }

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function adminOnlyAbilities(): array
    {
        $cases = [];

        foreach (['delete', 'setHiddenFlags'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, 'allowed'];
            $cases["{$ability}: client member"] = [$ability, UserType::Client, 'forbidden'];
            $cases["{$ability}: sub member"] = [$ability, UserType::Subcontractor, 'forbidden'];
        }

        return $cases;
    }

    #[DataProvider('adminOnlyAbilities')]
    public function test_admin_only_abilities(string $ability, UserType $type, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($user, 'creator')->create();

        $this->assertSame($expected, $this->outcome($user, $ability, $task));
    }

    /**
     * @return array<string, array{string, UserType}>
     */
    public static function abilitiesEveryMemberHas(): array
    {
        $cases = [];

        foreach (['assign', 'manageTags'] as $ability) {
            foreach (UserType::cases() as $type) {
                $cases["{$ability}: {$type->value}"] = [$ability, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('abilitiesEveryMemberHas')]
    public function test_every_member_may_assign_and_tag_a_task_someone_else_created(string $ability, UserType $type): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for(User::factory()->admin()->create(), 'creator')->create();

        $this->assertSame('allowed', $this->outcome($user, $ability, $task));
    }

    /**
     * @return array<string, array{string, UserType}>
     */
    public static function abilitiesOfMembersWhoCanBeHiddenFrom(): array
    {
        return array_filter(
            self::abilitiesEveryMemberHas(),
            fn (array $case): bool => $case[1] !== UserType::Admin,
        );
    }

    #[DataProvider('abilitiesOfMembersWhoCanBeHiddenFrom')]
    public function test_assigning_and_tagging_a_hidden_task_is_not_found(string $ability, UserType $type): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create([$type->hiddenFlagColumn() => true]);

        $this->assertSame('not found', $this->outcome($user, $ability, $task));
    }

    public function test_admin_only_abilities_are_not_found_for_hidden_tasks(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create();

        $this->assertSame('not found', $this->outcome($client, 'delete', $task));
    }

    /**
     * @return array<string, array{UserType, bool, string}>
     */
    public static function restoreMatrix(): array
    {
        return [
            'admin, trashed task' => [UserType::Admin, true, 'allowed'],
            'admin, task not trashed' => [UserType::Admin, false, 'forbidden'],
            'client member, trashed task' => [UserType::Client, true, 'not found'],
            'sub member, trashed task' => [UserType::Subcontractor, true, 'not found'],
            'client member, task not trashed' => [UserType::Client, false, 'forbidden'],
        ];
    }

    #[DataProvider('restoreMatrix')]
    public function test_restore_is_admin_only(UserType $type, bool $isTrashed, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = $this->taskIn($project);

        if ($isTrashed) {
            $task->delete();
        }

        $this->assertSame($expected, $this->outcome($user, 'restore', $task));
    }

    /**
     * @return array<string, array{UserType, Side, string}>
     */
    public static function viewSideMatrix(): array
    {
        return [
            'admin, client side' => [UserType::Admin, Side::Client, 'allowed'],
            'admin, sub side' => [UserType::Admin, Side::Subcontractor, 'allowed'],
            'client, client side' => [UserType::Client, Side::Client, 'allowed'],
            'client, sub side' => [UserType::Client, Side::Subcontractor, 'not found'],
            'sub, sub side' => [UserType::Subcontractor, Side::Subcontractor, 'allowed'],
            'sub, client side' => [UserType::Subcontractor, Side::Client, 'not found'],
        ];
    }

    #[DataProvider('viewSideMatrix')]
    public function test_view_side_only_shows_the_users_own_sides(UserType $type, Side $side, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = $this->taskIn($project);

        $this->assertSame($expected, $this->outcome($user, 'viewSide', [$task, $side]));
    }

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function timeAbilities(): array
    {
        return [
            'track: admin' => ['trackTime', UserType::Admin, 'allowed'],
            'track: sub' => ['trackTime', UserType::Subcontractor, 'allowed'],
            'track: client' => ['trackTime', UserType::Client, 'not found'],
            'view time: admin' => ['viewTime', UserType::Admin, 'allowed'],
            'view time: sub' => ['viewTime', UserType::Subcontractor, 'forbidden'],
            'view time: client' => ['viewTime', UserType::Client, 'not found'],
        ];
    }

    #[DataProvider('timeAbilities')]
    public function test_time_abilities(string $ability, UserType $type, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = $this->taskIn($project);

        $this->assertSame($expected, $this->outcome($user, $ability, $task));
    }

    public function test_sub_cannot_track_time_on_a_task_hidden_from_subs(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project, Side::Subcontractor);

        $this->assertSame('not found', $this->outcome($sub, 'trackTime', $task));
    }

    private function taskIn(Project $project, ?Side $taskHiddenFrom = null, ?Side $listHiddenFrom = null): Task
    {
        $list = TaskList::factory()->for($project);
        $list = match ($listHiddenFrom) {
            Side::Client => $list->hiddenFromClients(),
            Side::Subcontractor => $list->hiddenFromSubcontractors(),
            null => $list,
        };

        $task = Task::factory()->for($list);
        $task = match ($taskHiddenFrom) {
            Side::Client => $task->hiddenFromClients(),
            Side::Subcontractor => $task->hiddenFromSubcontractors(),
            null => $task,
        };

        return $task->create();
    }
}
