<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Mcp\Tools\CreateNotebookTool;
use App\Models\Notebook;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class CreateNotebookToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_creates_an_admins_only_notebook_from_markdown_by_default(): void
    {
        $admin = $this->admin();
        $project = Project::factory()->create();

        $response = $this->callTool($admin, CreateNotebookTool::class, [
            'project_id' => $project->id,
            'title' => 'Kickoff notes',
            'body' => 'Agree the *scope*',
        ]);

        $notebook = Notebook::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPaths(['notebook.id' => $notebook->id, 'notebook.audience' => 'admins']);
        $this->assertSame($project->id, $notebook->project_id);
        $this->assertSame('Kickoff notes', $notebook->title);
        $this->assertSame('<p>Agree the <em>scope</em></p>', $notebook->body);
        $this->assertSame(AttachmentAudience::AdminsOnly, $notebook->audience);
        $this->assertSame($admin->id, $notebook->author_id);
        $this->assertDatabaseHas('activities', ['notebook_id' => $notebook->id, 'type' => ActivityType::NotebookCreated->value, 'actor_id' => $admin->id]);
    }

    public function test_rejects_an_unknown_audience(): void
    {
        $response = $this->callTool($this->admin(), CreateNotebookTool::class, [
            'project_id' => Project::factory()->create()->id,
            'title' => 'Notes',
            'audience' => 'everyone',
        ]);

        $response->assertHasErrors();
        $this->assertDatabaseCount('notebooks', 0);
    }
}
