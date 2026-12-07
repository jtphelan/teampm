<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\SyncTaskTags;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class SyncTaskTagsTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_replaces_the_tags(): void
    {
        $task = Task::factory()->create();
        [$kept, $removed, $added] = Tag::factory()->count(3)->create()->all();
        $task->tags()->attach([$kept->id, $removed->id]);

        $result = app(SyncTaskTags::class)->handle(User::factory()->admin()->create(), $task, [$kept->id, $added->id]);

        $this->assertSame(['attached' => [$added->id], 'detached' => [$removed->id]], $result);
        $this->assertEqualsCanonicalizing([$kept->id, $added->id], $task->tags()->pluck('tags.id')->all());
    }

    public function test_rejects_an_unknown_tag(): void
    {
        $task = Task::factory()->create();

        $this->expectException(ValidationException::class);

        app(SyncTaskTags::class)->handle(User::factory()->admin()->create(), $task, [999]);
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
    public function test_member_replaces_the_tags_of_a_task_they_did_not_create(UserType $type): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        [$removed, $added] = Tag::factory()->count(2)->create()->all();
        $task->tags()->attach($removed);

        $result = app(SyncTaskTags::class)->handle($this->userOfType($type, $project), $task, [$added->id]);

        $this->assertSame(['attached' => [$added->id], 'detached' => [$removed->id]], $result);
        $this->assertSame([$added->id], $task->tags()->pluck('tags.id')->all());
    }

    #[DataProvider('nonAdminTypes')]
    public function test_member_cannot_use_a_tag_only_tasks_hidden_from_them_carry(UserType $type): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $task = Task::factory()->for($list)->create();
        $secretTag = Tag::factory()->create();
        Task::factory()->for($list)->create([$type->hiddenFlagColumn() => true])->tags()->attach($secretTag);

        try {
            app(SyncTaskTags::class)->handle($this->userOfType($type, $project), $task, [$secretTag->id]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Choose existing tags.'], $exception->errors()['tags']);
        }

        $this->assertSame(0, $task->tags()->count());
    }
}
