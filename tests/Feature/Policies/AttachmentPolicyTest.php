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

    private function taskIn(Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create();
    }
}
