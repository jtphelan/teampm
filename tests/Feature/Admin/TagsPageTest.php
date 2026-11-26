<?php

namespace Tests\Feature\Admin;

use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TagsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_tags_with_their_task_counts(): void
    {
        $tag = Tag::factory()->create(['name' => 'Urgent', 'color' => 'red']);
        $tag->tasks()->attach(Task::factory()->count(2)->create());

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.tags')
            ->assertSeeInOrder(['Urgent', 'Red', '2']);
    }

    public function test_admin_creates_a_tag_from_the_modal(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.tags')
            ->call('create')
            ->set('name', 'Design')
            ->set('color', 'violet')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tags', ['name' => 'Design', 'color' => 'violet']);
    }

    public function test_a_color_outside_the_palette_shows_a_validation_error(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.tags')
            ->call('create')
            ->set('name', 'Design')
            ->set('color', 'chartreuse')
            ->call('save')
            ->assertHasErrors('color');

        $this->assertDatabaseCount('tags', 0);
    }

    public function test_admin_edits_a_tag_from_the_modal(): void
    {
        $tag = Tag::factory()->create(['name' => 'Copy', 'color' => 'blue']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.tags')
            ->call('edit', $tag->id)
            ->assertSet('name', 'Copy')
            ->assertSet('color', 'blue')
            ->set('name', 'Copywriting')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tags', ['id' => $tag->id, 'name' => 'Copywriting', 'color' => 'blue']);
    }

    public function test_deleting_after_confirmation_removes_the_tag_from_its_tasks(): void
    {
        $tag = Tag::factory()->create(['name' => 'Urgent']);
        $task = Task::factory()->create();
        $task->tags()->attach($tag);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.tags')
            ->call('confirmDeletion', $tag->id)
            ->assertSee(__('“:name” will be removed from :count task.', ['name' => 'Urgent', 'count' => 1]))
            ->call('delete');

        $this->assertModelMissing($tag);
        $this->assertDatabaseMissing('tag_task', ['task_id' => $task->id]);
    }
}
