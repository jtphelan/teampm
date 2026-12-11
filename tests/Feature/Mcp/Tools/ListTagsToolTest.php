<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\ListTagsTool;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class ListTagsToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_counts_each_tags_total_and_open_tasks_in_a_project(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $alpha = Tag::factory()->create(['name' => 'Alpha', 'color' => 'sky']);
        $beta = Tag::factory()->create(['name' => 'Beta']);
        Task::factory()->for($list)->create()->tags()->attach($alpha);
        Task::factory()->for($list)->completed()->create()->tags()->attach($alpha);
        Task::factory()->create()->tags()->attach([$alpha->id, $beta->id]);

        $response = $this->callTool($this->admin(), ListTagsTool::class, ['project_id' => $project->id]);

        $response->assertOk();
        $response->assertStructuredContentPath('tags', [
            ['id' => $alpha->id, 'name' => 'Alpha', 'color' => 'sky', 'project_tasks' => 2, 'project_open_tasks' => 1],
            ['id' => $beta->id, 'name' => 'Beta', 'color' => $beta->color, 'project_tasks' => 0, 'project_open_tasks' => 0],
        ]);
    }

    public function test_returns_tags_matching_the_query_without_counts(): void
    {
        $design = Tag::factory()->create(['name' => 'Design']);
        Tag::factory()->create(['name' => 'Backend']);

        $response = $this->callTool($this->admin(), ListTagsTool::class, ['query' => 'sig']);

        $response->assertStructuredContentPath('tags', [['id' => $design->id, 'name' => 'Design', 'color' => $design->color]]);
    }
}
