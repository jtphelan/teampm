<?php

namespace Tests\Feature\Visibility;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * Visibility checks read a task's project_id, so it must always match the project of the task's list.
 */
class TaskProjectIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_fills_the_project_from_the_task_list(): void
    {
        $list = TaskList::factory()->create();
        $task = new Task(['task_list_id' => $list->id, 'title' => 'Draft copy']);
        $task->forceFill(['creator_id' => User::factory()->admin()->create()->id]);

        $task->save();

        $this->assertSame($list->project_id, $task->project_id);
    }

    public function test_saving_rejects_a_project_that_differs_from_the_task_lists(): void
    {
        $list = TaskList::factory()->create();
        $otherList = TaskList::factory()->create();
        $task = new Task(['task_list_id' => $list->id, 'title' => 'Draft copy']);
        $task->forceFill([
            'project_id' => $otherList->project_id,
            'creator_id' => User::factory()->admin()->create()->id,
        ]);

        $this->expectException(LogicException::class);

        $task->save();
    }

    public function test_moving_a_task_to_another_projects_list_without_its_project_is_rejected(): void
    {
        $task = Task::factory()->create();
        $otherList = TaskList::factory()->create();

        $this->expectException(LogicException::class);

        $task->update(['task_list_id' => $otherList->id]);
    }

    public function test_moving_a_task_with_its_project_is_saved(): void
    {
        $task = Task::factory()->create();
        $otherList = TaskList::factory()->create();

        $task->forceFill(['task_list_id' => $otherList->id, 'project_id' => $otherList->project_id])->save();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'task_list_id' => $otherList->id,
            'project_id' => $otherList->project_id,
        ]);
    }

    public function test_saving_rejects_a_missing_task_list(): void
    {
        $task = new Task(['title' => 'Orphan']);
        $task->forceFill(['creator_id' => User::factory()->admin()->create()->id]);

        $this->expectException(LogicException::class);

        $task->save();
    }
}
