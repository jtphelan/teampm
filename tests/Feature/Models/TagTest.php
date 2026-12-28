<?php

namespace Tests\Feature\Models;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TagTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_a_client_may_use_tags_on_tasks_they_can_see_and_unused_tags_but_none_only_hidden_tasks_carry(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $shared = Tag::factory()->create(['name' => 'Shared']);
        $unused = Tag::factory()->create(['name' => 'Unused']);
        $subOnly = Tag::factory()->create(['name' => 'Sub only']);
        $trashedOnly = Tag::factory()->create(['name' => 'Trashed only']);
        $otherProjectOnly = Tag::factory()->create(['name' => 'Other project only']);
        Task::factory()->for($list)->create()->tags()->attach($shared);
        Task::factory()->for($list)->hiddenFromClients()->create()->tags()->attach([$subOnly->id, $shared->id]);
        Task::factory()->for(TaskList::factory()->for($project)->hiddenFromClients())->create()->tags()->attach($subOnly);
        tap(Task::factory()->for($list)->create(), fn (Task $task) => $task->tags()->attach($trashedOnly))->delete();
        Task::factory()->create()->tags()->attach($otherProjectOnly);

        $this->assertSame([$shared->id, $unused->id], Tag::query()->usableBy($client)->orderBy('name')->pluck('id')->all());
        $this->assertSame(5, Tag::query()->usableBy(User::factory()->admin()->create())->count());
    }

    public function test_a_deactivated_user_may_use_no_tags(): void
    {
        Tag::factory()->create();

        $this->assertSame(0, Tag::query()->usableBy(User::factory()->admin()->deactivated()->create())->count());
    }
}
