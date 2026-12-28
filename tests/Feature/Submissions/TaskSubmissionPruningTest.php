<?php

namespace Tests\Feature\Submissions;

use App\Models\TaskSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TaskSubmissionPruningTest extends TestCase
{
    use RefreshDatabase;

    public function test_pruning_deletes_old_and_long_expired_submissions_with_their_held_files(): void
    {
        Storage::fake(TaskSubmission::FILES_DISK);
        $this->freezeTime();
        $disk = Storage::disk(TaskSubmission::FILES_DISK);
        $oldConfirmed = TaskSubmission::factory()->confirmed()->create(['created_at' => now()->subDays(91)]);
        $recentConfirmed = TaskSubmission::factory()->confirmed()->create(['created_at' => now()->subDays(30)]);
        $longExpired = TaskSubmission::factory()->create([
            'expires_at' => now()->subDays(8),
            'files' => [['path' => 'task-submissions/a/1', 'name' => 'brief.pdf', 'size' => 3]],
        ]);
        $recentlyExpired = TaskSubmission::factory()->create([
            'expires_at' => now()->subDays(2),
            'files' => [['path' => 'task-submissions/b/1', 'name' => 'brief.pdf', 'size' => 3]],
        ]);
        $disk->put('task-submissions/a/1', 'old');
        $disk->put('task-submissions/b/1', 'new');

        $this->artisan('model:prune', ['--model' => [TaskSubmission::class]])->assertSuccessful();

        $this->assertModelMissing($oldConfirmed);
        $this->assertModelMissing($longExpired);
        $this->assertModelExists($recentConfirmed);
        $this->assertModelExists($recentlyExpired);
        $disk->assertMissing('task-submissions/a');
        $disk->assertExists('task-submissions/b/1');
    }
}
