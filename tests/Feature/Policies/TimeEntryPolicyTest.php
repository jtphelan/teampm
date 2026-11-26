<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TimeEntryPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function listingMatrix(): array
    {
        return [
            'list: admin' => ['viewAny', UserType::Admin, 'allowed'],
            'list: sub' => ['viewAny', UserType::Subcontractor, 'allowed'],
            'list: client' => ['viewAny', UserType::Client, 'not found'],
            'reports: admin' => ['viewReports', UserType::Admin, 'allowed'],
            'reports: sub' => ['viewReports', UserType::Subcontractor, 'not found'],
            'reports: client' => ['viewReports', UserType::Client, 'not found'],
        ];
    }

    #[DataProvider('listingMatrix')]
    public function test_listing_and_reports(string $ability, UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, $ability, TimeEntry::class));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function entryMatrix(): array
    {
        $cases = [];

        foreach (['view', 'update', 'delete'] as $ability) {
            $cases["{$ability}: owner"] = [$ability, 'owner', 'allowed'];
            $cases["{$ability}: admin"] = [$ability, 'admin', 'allowed'];
            $cases["{$ability}: another sub"] = [$ability, 'other sub', 'not found'];
            $cases["{$ability}: client"] = [$ability, 'client', 'not found'];
        }

        return $cases;
    }

    #[DataProvider('entryMatrix')]
    public function test_entries_belong_to_their_owner_and_admins(string $ability, string $actor, string $expected): void
    {
        $owner = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($owner)->create();
        $user = match ($actor) {
            'owner' => $owner,
            'admin' => User::factory()->admin()->create(),
            'other sub' => User::factory()->subcontractor()->create(),
            'client' => User::factory()->client()->create(),
        };

        $this->assertSame($expected, $this->outcome($user, $ability, $entry));
    }

    /**
     * @return array<string, array{UserType, bool, string}>
     */
    public static function createMatrix(): array
    {
        return [
            'admin, not a member' => [UserType::Admin, false, 'allowed'],
            'sub member' => [UserType::Subcontractor, true, 'allowed'],
            'sub, not a member' => [UserType::Subcontractor, false, 'not found'],
            'client member' => [UserType::Client, true, 'not found'],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_create_requires_a_visible_task(UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $this->assertSame($expected, $this->outcome($user, 'create', [TimeEntry::class, $task]));
    }

    public function test_sub_cannot_log_time_on_a_task_hidden_from_subs(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();

        $this->assertSame('not found', $this->outcome($sub, 'create', [TimeEntry::class, $task]));
    }
}
