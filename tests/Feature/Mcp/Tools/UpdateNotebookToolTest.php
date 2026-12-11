<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Mcp\Tools\UpdateNotebookTool;
use App\Models\Notebook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class UpdateNotebookToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_changes_only_the_fields_given(): void
    {
        $admin = $this->admin();
        $notebook = Notebook::factory()->create(['title' => 'Old', 'body' => '<p>Keep this</p>', 'body_text' => 'Keep this']);

        $response = $this->callTool($admin, UpdateNotebookTool::class, ['notebook_id' => $notebook->id, 'title' => 'New']);

        $response->assertOk();
        $response->assertStructuredContentPaths(['notebook.title' => 'New', 'notebook.audience' => 'both']);
        $notebook->refresh();
        $this->assertSame('New', $notebook->title);
        $this->assertSame('<p>Keep this</p>', $notebook->body);
        $this->assertSame(AttachmentAudience::Both, $notebook->audience);
        $this->assertSame($admin->id, $notebook->updated_by_id);
        $this->assertDatabaseHas('activities', ['notebook_id' => $notebook->id, 'type' => ActivityType::NotebookUpdated->value, 'actor_id' => $admin->id]);
    }

    public function test_replaces_the_body_from_markdown(): void
    {
        $notebook = Notebook::factory()->create(['title' => 'Notes']);

        $response = $this->callTool($this->admin(), UpdateNotebookTool::class, ['notebook_id' => $notebook->id, 'body' => '- One']);

        $response->assertOk();
        $notebook->refresh();
        $this->assertSame('Notes', $notebook->title);
        $this->assertSame("<ul>\n<li>One</li>\n</ul>", $notebook->body);
    }
}
