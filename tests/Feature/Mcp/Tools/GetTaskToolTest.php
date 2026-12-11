<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\GetTaskTool;
use App\Models\Comment;
use App\Models\Project;
use App\Models\TimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class GetTaskToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, RefreshDatabase;

    public function test_returns_both_sides_the_latest_comments_and_logged_time(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $task->forceFill([
            'client_description' => '<p>Client <strong>brief</strong></p>',
            'subcontractor_description' => '<ul><li>Step one</li></ul>',
        ])->save();
        $clientComments = collect(range(1, 3))->map(fn (int $minute): Comment => Comment::factory()->for($task)->clientSide()->create([
            'body_text' => "Client comment {$minute}",
            'created_at' => now()->subMinutes(10 - $minute),
        ]));
        $subComment = Comment::factory()->for($task)->subcontractorSide()->create(['body_text' => 'Sub comment']);
        TimeEntry::factory()->for($task)->create(['minutes' => 30]);
        TimeEntry::factory()->for($task)->create(['minutes' => 45]);

        $response = $this->callTool($this->admin(), GetTaskTool::class, ['task_id' => $task->id, 'comments_per_side' => 2]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'id' => $task->id,
            'descriptions.client' => 'Client brief',
            'descriptions.subcontractor' => '- Step one',
            'comments.client.total' => 3,
            'comments.client.latest.*.id' => [$clientComments[1]->id, $clientComments[2]->id],
            'comments.client.latest.1.text' => 'Client comment 3',
            'comments.subcontractor.latest.*.id' => [$subComment->id],
            'logged_minutes' => 75,
            'url' => route('projects.tasks.show', [$project, $task]),
        ]);
    }
}
