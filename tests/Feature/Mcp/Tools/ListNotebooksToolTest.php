<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\ListNotebooksTool;
use App\Models\Notebook;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class ListNotebooksToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_returns_the_projects_notebooks_most_recently_updated_first(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $older = Notebook::factory()->for($project)->adminsOnly()->create(['updated_at' => now()->subDay()]);
        $newer = Notebook::factory()->for($project)->create();
        Notebook::factory()->create();

        $response = $this->callTool($this->admin(), ListNotebooksTool::class, ['project_id' => $project->id]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'notebooks.*.id' => [$newer->id, $older->id],
            'notebooks.1.audience' => 'admins',
            'notebooks.0.url' => route('projects.notebooks.show', [$project, $newer]),
        ]);
    }
}
