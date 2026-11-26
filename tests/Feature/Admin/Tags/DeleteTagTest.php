<?php

namespace Tests\Feature\Admin\Tags;

use App\Actions\Admin\Tags\DeleteTag;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteTagTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_tag_detaches_it_from_every_task_including_trashed_ones(): void
    {
        $tag = Tag::factory()->create();
        $otherTag = Tag::factory()->create();
        $task = Task::factory()->create();
        $trashedTask = Task::factory()->create();
        $task->tags()->attach([$tag->id, $otherTag->id]);
        $trashedTask->tags()->attach($tag);
        $trashedTask->delete();

        app(DeleteTag::class)->handle(User::factory()->admin()->create(), $tag);

        $this->assertModelMissing($tag);
        $this->assertDatabaseMissing('tag_task', ['tag_id' => $tag->id]);
        $this->assertDatabaseHas('tag_task', ['task_id' => $task->id, 'tag_id' => $otherTag->id]);
    }
}
