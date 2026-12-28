<?php

namespace Tests\Feature\Policies;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AttachmentPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, AttachmentAudience, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, client file' => [UserType::Admin, AttachmentAudience::Client, 'allowed'],
            'admin, sub file' => [UserType::Admin, AttachmentAudience::Subcontractor, 'allowed'],
            'admin, shared file' => [UserType::Admin, AttachmentAudience::Both, 'allowed'],
            'admin, admins-only file' => [UserType::Admin, AttachmentAudience::AdminsOnly, 'allowed'],
            'client, admins-only file' => [UserType::Client, AttachmentAudience::AdminsOnly, 'not found'],
            'sub, admins-only file' => [UserType::Subcontractor, AttachmentAudience::AdminsOnly, 'not found'],
            'client, client file' => [UserType::Client, AttachmentAudience::Client, 'allowed'],
            'client, sub file' => [UserType::Client, AttachmentAudience::Subcontractor, 'not found'],
            'client, shared file' => [UserType::Client, AttachmentAudience::Both, 'allowed'],
            'sub, sub file' => [UserType::Subcontractor, AttachmentAudience::Subcontractor, 'allowed'],
            'sub, client file' => [UserType::Subcontractor, AttachmentAudience::Client, 'not found'],
            'sub, shared file' => [UserType::Subcontractor, AttachmentAudience::Both, 'allowed'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_follows_the_audience(UserType $type, AttachmentAudience $audience, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $attachment = Attachment::factory()->for($this->taskIn($project))->forAudience($audience)->create();

        $this->assertSame($expected, $this->outcome($user, 'view', $attachment));
    }

    #[DataProvider('viewMatrix')]
    public function test_view_of_a_project_file_follows_the_audience(UserType $type, AttachmentAudience $audience, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $attachment = Attachment::factory()->projectFile($project)->forAudience($audience)->create();

        $this->assertSame($expected, $this->outcome($user, 'view', $attachment));
    }

    #[DataProvider('nonAdminTypes')]
    public function test_a_shared_project_file_is_not_found_for_non_members(UserType $type): void
    {
        $user = $this->userOfType($type);
        $attachment = Attachment::factory()->projectFile(Project::factory()->create())->forAudience(AttachmentAudience::Both)->create();

        $this->assertSame('not found', $this->outcome($user, 'view', $attachment));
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
    public function test_shared_file_is_not_found_for_non_members(UserType $type): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type);
        $attachment = Attachment::factory()->for($this->taskIn($project))->forAudience(AttachmentAudience::Both)->create();

        $this->assertSame('not found', $this->outcome($user, 'view', $attachment));
    }

    public function test_shared_file_on_a_task_hidden_from_clients_is_not_found_for_clients(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create();
        $attachment = Attachment::factory()->for($task)->forAudience(AttachmentAudience::Both)->create();

        $this->assertSame('not found', $this->outcome($client, 'view', $attachment));
    }

    public function test_file_on_a_trashed_task_is_not_found(): void
    {
        $admin = User::factory()->admin()->create();
        $attachment = Attachment::factory()->create();
        $attachment->task->delete();

        $this->assertSame('not found', $this->outcome($admin, 'view', $attachment->fresh()));
    }

    /**
     * @return array<string, array{UserType, AttachmentAudience, string}>
     */
    public static function createMatrix(): array
    {
        return [
            'admin, client' => [UserType::Admin, AttachmentAudience::Client, 'allowed'],
            'admin, sub' => [UserType::Admin, AttachmentAudience::Subcontractor, 'allowed'],
            'admin, both' => [UserType::Admin, AttachmentAudience::Both, 'allowed'],
            'admin, admins only' => [UserType::Admin, AttachmentAudience::AdminsOnly, 'allowed'],
            'client, admins only' => [UserType::Client, AttachmentAudience::AdminsOnly, 'not found'],
            'sub, admins only' => [UserType::Subcontractor, AttachmentAudience::AdminsOnly, 'not found'],
            'client, client' => [UserType::Client, AttachmentAudience::Client, 'allowed'],
            'client, both' => [UserType::Client, AttachmentAudience::Both, 'forbidden'],
            'client, sub' => [UserType::Client, AttachmentAudience::Subcontractor, 'not found'],
            'sub, sub' => [UserType::Subcontractor, AttachmentAudience::Subcontractor, 'allowed'],
            'sub, both' => [UserType::Subcontractor, AttachmentAudience::Both, 'forbidden'],
            'sub, client' => [UserType::Subcontractor, AttachmentAudience::Client, 'not found'],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_create_limits_the_audience_to_the_users_own_side(UserType $type, AttachmentAudience $audience, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $task = $this->taskIn($project);

        $this->assertSame($expected, $this->outcome($user, 'create', [Attachment::class, $task, $audience]));
    }

    /**
     * @return array<string, array{UserType, AttachmentAudience}>
     */
    public static function ownSideAudiences(): array
    {
        return [
            'client' => [UserType::Client, AttachmentAudience::Client],
            'subcontractor' => [UserType::Subcontractor, AttachmentAudience::Subcontractor],
        ];
    }

    #[DataProvider('ownSideAudiences')]
    public function test_create_is_not_found_for_non_members(UserType $type, AttachmentAudience $audience): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type);
        $task = $this->taskIn($project);

        $this->assertSame('not found', $this->outcome($user, 'create', [Attachment::class, $task, $audience]));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function deleteMatrix(): array
    {
        return [
            'uploader' => ['uploader', 'allowed'],
            'another client' => ['other client', 'forbidden'],
            'admin' => ['admin', 'allowed'],
        ];
    }

    #[DataProvider('deleteMatrix')]
    public function test_delete_is_limited_to_the_uploader_and_admins(string $actor, string $expected): void
    {
        $project = Project::factory()->create();
        $uploader = $this->userOfType(UserType::Client, $project);
        $attachment = Attachment::factory()
            ->for($this->taskIn($project))
            ->for($uploader, 'uploader')
            ->forAudience(AttachmentAudience::Client)
            ->create();
        $user = match ($actor) {
            'uploader' => $uploader,
            'other client' => $this->userOfType(UserType::Client, $project),
            'admin' => User::factory()->admin()->create(),
        };

        $this->assertSame($expected, $this->outcome($user, 'delete', $attachment));
    }

    /**
     * @return array<string, array{UserType, bool, string}>
     */
    public static function createForProjectMatrix(): array
    {
        return [
            'admin' => [UserType::Admin, false, 'allowed'],
            'client member' => [UserType::Client, true, 'forbidden'],
            'sub member' => [UserType::Subcontractor, true, 'forbidden'],
            'client, not a member' => [UserType::Client, false, 'not found'],
            'sub, not a member' => [UserType::Subcontractor, false, 'not found'],
        ];
    }

    #[DataProvider('createForProjectMatrix')]
    public function test_only_admins_add_project_files(UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $isMember ? $project : null);

        foreach (AttachmentAudience::cases() as $audience) {
            $this->assertSame($expected, $this->outcome($user, 'createForProject', [Attachment::class, $project, $audience]), $audience->value);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function projectFileDeleteMatrix(): array
    {
        return [
            'admin' => ['admin', 'allowed'],
            'client who uploaded it' => ['uploader', 'forbidden'],
        ];
    }

    #[DataProvider('projectFileDeleteMatrix')]
    public function test_only_admins_delete_project_files(string $actor, string $expected): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $attachment = Attachment::factory()->projectFile($project)->for($client, 'uploader')->forAudience(AttachmentAudience::Client)->create();
        $user = $actor === 'admin' ? User::factory()->admin()->create() : $client;

        $this->assertSame($expected, $this->outcome($user, 'delete', $attachment));
    }

    private function taskIn(Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create();
    }
}
