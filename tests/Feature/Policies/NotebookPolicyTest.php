<?php

namespace Tests\Feature\Policies;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class NotebookPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, AttachmentAudience, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, client notebook' => [UserType::Admin, AttachmentAudience::Client, 'allowed'],
            'admin, sub notebook' => [UserType::Admin, AttachmentAudience::Subcontractor, 'allowed'],
            'admin, shared notebook' => [UserType::Admin, AttachmentAudience::Both, 'allowed'],
            'admin, admins-only notebook' => [UserType::Admin, AttachmentAudience::AdminsOnly, 'allowed'],
            'client, client notebook' => [UserType::Client, AttachmentAudience::Client, 'allowed'],
            'client, sub notebook' => [UserType::Client, AttachmentAudience::Subcontractor, 'not found'],
            'client, shared notebook' => [UserType::Client, AttachmentAudience::Both, 'allowed'],
            'client, admins-only notebook' => [UserType::Client, AttachmentAudience::AdminsOnly, 'not found'],
            'sub, sub notebook' => [UserType::Subcontractor, AttachmentAudience::Subcontractor, 'allowed'],
            'sub, client notebook' => [UserType::Subcontractor, AttachmentAudience::Client, 'not found'],
            'sub, shared notebook' => [UserType::Subcontractor, AttachmentAudience::Both, 'allowed'],
            'sub, admins-only notebook' => [UserType::Subcontractor, AttachmentAudience::AdminsOnly, 'not found'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_follows_the_audience(UserType $type, AttachmentAudience $audience, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $notebook = Notebook::factory()->for($project)->forAudience($audience)->create();

        $this->assertSame($expected, $this->outcome($user, 'view', $notebook));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdmins(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdmins')]
    public function test_a_shared_notebook_is_not_found_outside_the_viewers_projects(UserType $type): void
    {
        $notebook = Notebook::factory()->forAudience(AttachmentAudience::Both)->create();

        $this->assertSame('not found', $this->outcome($this->userOfType($type), 'view', $notebook));
    }

    public function test_a_trashed_notebook_is_not_found(): void
    {
        $notebook = Notebook::factory()->create();
        $notebook->delete();

        $this->assertSame('not found', $this->outcome(User::factory()->admin()->create(), 'view', $notebook));
    }

    #[DataProvider('nonAdmins')]
    public function test_only_admins_write_notebooks(UserType $type): void
    {
        $project = Project::factory()->create();
        $member = $this->userOfType($type, $project);
        $admin = User::factory()->admin()->create();
        $notebook = Notebook::factory()->for($project)->forAudience(AttachmentAudience::Both)->create();

        $this->assertSame('forbidden', $this->outcome($member, 'create', [Notebook::class, $project]));
        $this->assertSame('forbidden', $this->outcome($member, 'update', $notebook));
        $this->assertSame('forbidden', $this->outcome($member, 'delete', $notebook));
        $this->assertSame('not found', $this->outcome($this->userOfType($type), 'create', [Notebook::class, $project]));
        $this->assertSame('allowed', $this->outcome($admin, 'create', [Notebook::class, $project]));
        $this->assertSame('allowed', $this->outcome($admin, 'update', $notebook));
        $this->assertSame('allowed', $this->outcome($admin, 'delete', $notebook));
    }
}
