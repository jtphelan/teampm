<?php

namespace Tests\Feature\Policies;

use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CommentPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, bool, Side, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, client comment' => [UserType::Admin, false, Side::Client, 'allowed'],
            'admin, sub comment' => [UserType::Admin, false, Side::Subcontractor, 'allowed'],
            'client member, client comment' => [UserType::Client, true, Side::Client, 'allowed'],
            'client member, sub comment' => [UserType::Client, true, Side::Subcontractor, 'not found'],
            'client, not a member' => [UserType::Client, false, Side::Client, 'not found'],
            'sub member, sub comment' => [UserType::Subcontractor, true, Side::Subcontractor, 'allowed'],
            'sub member, client comment' => [UserType::Subcontractor, true, Side::Client, 'not found'],
            'sub, not a member' => [UserType::Subcontractor, false, Side::Subcontractor, 'not found'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_follows_side_and_task_access(UserType $type, bool $isMember, Side $side, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $comment = $this->commentOn($this->taskIn($project), $side);

        $this->assertSame($expected, $this->outcome($user, 'view', $comment));
    }

    public function test_own_side_comment_on_a_hidden_task_is_not_found(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create();
        $comment = Comment::factory()->for($task)->for($client, 'author')->clientSide()->create();

        $this->assertSame('not found', $this->outcome($client, 'view', $comment));
    }

    public function test_trashed_comment_is_not_found_even_for_its_author(): void
    {
        $admin = User::factory()->admin()->create();
        $comment = Comment::factory()->for($admin, 'author')->create();
        $comment->delete();

        $this->assertSame('not found', $this->outcome($admin, 'view', $comment));
    }

    public function test_comment_on_a_trashed_task_is_not_found(): void
    {
        $admin = User::factory()->admin()->create();
        $comment = Comment::factory()->create();
        $comment->task->delete();

        $this->assertSame('not found', $this->outcome($admin, 'view', $comment->fresh()));
    }

    /**
     * @return array<string, array{UserType, bool, Side, string}>
     */
    public static function createMatrix(): array
    {
        return [
            'admin, client side' => [UserType::Admin, false, Side::Client, 'allowed'],
            'admin, sub side' => [UserType::Admin, false, Side::Subcontractor, 'allowed'],
            'client member, client side' => [UserType::Client, true, Side::Client, 'allowed'],
            'client member, sub side' => [UserType::Client, true, Side::Subcontractor, 'not found'],
            'client, not a member' => [UserType::Client, false, Side::Client, 'not found'],
            'sub member, sub side' => [UserType::Subcontractor, true, Side::Subcontractor, 'allowed'],
            'sub member, client side' => [UserType::Subcontractor, true, Side::Client, 'not found'],
            'sub, not a member' => [UserType::Subcontractor, false, Side::Subcontractor, 'not found'],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_create_is_limited_to_the_users_sides_of_visible_tasks(UserType $type, bool $isMember, Side $side, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);
        $task = $this->taskIn($project);

        $this->assertSame($expected, $this->outcome($user, 'create', [Comment::class, $task, $side]));
    }

    public function test_create_is_not_found_on_a_trashed_task(): void
    {
        $admin = User::factory()->admin()->create();
        $task = Task::factory()->create();
        $task->delete();

        $this->assertSame('not found', $this->outcome($admin, 'create', [Comment::class, $task, Side::Client]));
    }

    public function test_create_is_not_found_on_a_task_hidden_from_the_user(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();

        $this->assertSame('not found', $this->outcome($sub, 'create', [Comment::class, $task, Side::Subcontractor]));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function authorMatrix(): array
    {
        return [
            'update: author' => ['update', 'author', 'allowed'],
            'update: another client' => ['update', 'other client', 'forbidden'],
            'update: admin' => ['update', 'admin', 'forbidden'],
            'delete: author' => ['delete', 'author', 'allowed'],
            'delete: another client' => ['delete', 'other client', 'forbidden'],
            'delete: admin' => ['delete', 'admin', 'allowed'],
            'transfer: author' => ['transfer', 'author', 'not found'],
            'transfer: another client' => ['transfer', 'other client', 'not found'],
            'transfer: admin' => ['transfer', 'admin', 'allowed'],
        ];
    }

    #[DataProvider('authorMatrix')]
    public function test_author_and_admin_abilities_on_a_client_comment(string $ability, string $actor, string $expected): void
    {
        $project = Project::factory()->create();
        $author = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($this->taskIn($project))->for($author, 'author')->clientSide()->create();
        $user = match ($actor) {
            'author' => $author,
            'other client' => $this->userOfType(UserType::Client, $project),
            'admin' => User::factory()->admin()->create(),
        };

        $this->assertSame($expected, $this->outcome($user, $ability, $comment));
    }

    public function test_sub_cannot_transfer_their_own_comment(): void
    {
        $project = Project::factory()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $comment = Comment::factory()->for($this->taskIn($project))->for($sub, 'author')->subcontractorSide()->create();

        $this->assertSame('not found', $this->outcome($sub, 'transfer', $comment));
    }

    public function test_author_cannot_update_a_trashed_comment(): void
    {
        $project = Project::factory()->create();
        $author = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($this->taskIn($project))->for($author, 'author')->clientSide()->create();
        $comment->delete();

        $this->assertSame('not found', $this->outcome($author, 'update', $comment));
    }

    private function taskIn(Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->create();
    }

    private function commentOn(Task $task, Side $side): Comment
    {
        return Comment::factory()->for($task)->create(['side' => $side]);
    }
}
