<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\GetNotebookTool;
use App\Models\Notebook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class GetNotebookToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_returns_the_notebook_as_text_and_html(): void
    {
        $notebook = Notebook::factory()->create(['title' => 'Kickoff', 'body' => '<p>Agree the <strong>scope</strong></p>', 'body_text' => 'Agree the scope']);

        $response = $this->callTool($this->admin(), GetNotebookTool::class, ['notebook_id' => $notebook->id]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'id' => $notebook->id,
            'title' => 'Kickoff',
            'audience' => 'both',
            'text' => 'Agree the scope',
            'html' => '<p>Agree the <strong>scope</strong></p>',
        ]);
    }

    public function test_rejects_a_notebook_that_does_not_exist(): void
    {
        $response = $this->callTool($this->admin(), GetNotebookTool::class, ['notebook_id' => 999]);

        $response->assertHasErrors(['There is no notebook with id 999 that you can see.']);
    }
}
